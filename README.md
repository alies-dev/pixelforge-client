# Pixelforge client

A Laravel 13, Vue 3 and Inertia v3 app where signed-in users generate images through the asynchronous
[Pixelforge](https://pixelforge.promptedit.dev/docs) API. Users see a guaranteed price range before they submit, follow
each generation live, and pay exactly what Pixelforge charged plus 25%, never more than the maximum they were shown.
Failed generations are free. Webhooks are verified and applied exactly once, whatever the delivery order.
Accounts start with $1.00, and **Buy credits** adds demo credit without taking payment.

- **Deployed app:** https://pixelforge-client-production-cax8d2.laravel.cloud
- **Demo account:** `demo@pixelforge.test` / `pixelforge-demo-2026`. It can generate images, buy credits and open the
  [admin report](#admin-report); its email, password and security settings are read-only. Or register your own account
  (no email verification).

## Run it locally

Requirements: PHP 8.5 with `pdo_pgsql`, Composer, Node 24, Docker.

```bash
docker compose up -d --wait          # Postgres 18 on port 54329 (databases pixelforge and pixelforge_test)
composer setup                       # install, .env, app key, migrations, npm install, build
php artisan db:seed                  # the demo user (DEMO_USER_EMAIL / DEMO_USER_PASSWORD in .env)
composer dev                         # web server, queue worker, Vite and logs
php artisan schedule:work            # in another terminal: reconciliation and credit checks
```

In `.env`, set the key of a Pixelforge API key **made for this environment** (one key per environment, so each
environment receives only its own webhooks and `GET /v1/usage` matches its own records):

```dotenv
PIXELFORGE_API_KEY=pf_...
PIXELFORGE_WEBHOOK_SECRET=whsec_...
```

Webhooks need a public URL. Start a tunnel (for example `cloudflared tunnel --url http://localhost:8000` or
`expose share http://localhost:8000`) and set `https://<tunnel>/webhooks/pixelforge` as the key's webhook URL in the
Pixelforge dashboard; "Send test event" should get a `204`. Without a tunnel the app still works: the reconciler polls
generations whose webhooks do not arrive, so they finish within about two minutes.

Prompt keywords force behaviour: `[succeed]`, `[fail]`, `[blocked]`, `[overloaded]`, `[slow]`, `[duplicate]`.

Checks (the same ones CI runs): `composer ci:check` (Pint, Larastan at level max, Pest, ESLint and Prettier through
`vp check`, `vue-tsc`) and `npm run build`. Tests never call Pixelforge: `phpunit.xml` forces fake credentials and every
test runs with `Http::preventStrayRequests()`.

## How it works

```
Browser ─ POST /generations/estimate (debounced) ─► GenerationController@estimate ─► Pricing::estimate (cached GET /v1/pricing)
Browser ─ POST /generations {params, quoted_max_n} ► CreateGeneration: re-quote, check credits, reserve by inserting a waiting row
                                                    └► FillPixelforgeSlots: oldest waiting rows ─► submitting ─► SubmitGeneration job
SubmitGeneration ─ POST /v1/generations (Idempotency-Key = our id) ─► GenerationLifecycle::apply / reject
Pixelforge ─ POST /webhooks/pixelforge ─► VerifyPixelforgeSignature ─► PixelforgeWebhookController ─► GenerationLifecycle::apply
Scheduler (every minute) ─ pixelforge:reconcile ─► GET /v1/generations/{id} for quiet generations, resend stuck submissions,
                                                   retry image copies, fill free slots
                         └ credits:check ─► alert on negative available credit
GenerationLifecycle (after commit) ─► GenerationStatusChanged, EstimateExceeded, CopyGenerationImage, FillPixelforgeSlots
Browser ◄─ usePoll every 2.5 s (history and balance, only while something is in flight, paused in background tabs)
Operator ─ GET /admin/report ─► SpendReport (one aggregate over generations); deferred: UsageReconciliation ─► GET /v1/usage
```

### Two tables carry the money

`generations` is one row per image a user asked for, and mirrors exactly one Pixelforge generation. Its UUIDv7 id is
also the `Idempotency-Key` and `metadata.generation_id` sent to Pixelforge. It has to be globally unique because
idempotency keys are scoped to the Pixelforge account (shared by the local and the deployed key) and never expire.

`ledger_entries` is append-only (the model refuses updates and deletes). `grant` and `purchase` add credits.
A succeeded generation writes one `charge` in the same transaction as the status change.

Postgres enforces the once only, cap and nullability constraints. Tests verify the pricing formula:

| Constraint                                                      | Guarantees                                          |
| --------------------------------------------------------------- | --------------------------------------------------- |
| `UNIQUE (generation_id, type)` on `ledger_entries`              | a generation is charged at most once                |
| `UNIQUE (purchase_id)` and a partial unique index on grants     | a purchase key and a welcome grant each credit once |
| `CHECK` on ledger type, amount sign and ID presence             | charges debit; grants and purchases credit          |
| `CHECK` on each money column, requiring a value only on success | failed generations carry neither cost nor charge    |
| `CHECK (charge_n <= estimate_max_n)`                            | nobody pays more than the maximum they were shown   |
| `PRIMARY KEY` on `webhook_events.id` (the `evt_` id)            | an event is recorded once                           |

A third table, `webhook_events`, keeps every signed event once with its full payload, for audit and debugging.

### Money

All amounts are integer **nanodollars** (`bigint`, 1 USD = 10^9 n$). `App\Pricing\Pricing` is the boundary for decimals
and rounding: `brick/math` turns rates and USD strings into nanodollars there, and every rounded display string comes
from it. Elsewhere money is only added and subtracted as integers. The browser does no money math: the server sends
display strings.

- **Provider cost** is `Σ tokens × rate / 10^6` from the generation's own `rates` and `usage`, never from current
  pricing. It must be a whole number of nanodollars; a sub-nanodollar amount throws instead of rounding silently,
  because rounding would break the match with `GET /v1/usage`.
- **User charge** is `min(ceil(cost × 1.25), estimate_max_n)`: rounded up once on the total so we never lose money
  (the error is below 1 n$ per generation), and capped at the quote. When the cap applies, `EstimateExceeded` is logged
  and sent to analytics; we absorb the difference.
- **Estimate** follows the documented contract, read from `GET /v1/pricing` (cached for 10 minutes, never
  hardcoded): output and reference image tokens are exact, text tokens are `ceil(characters / 4)` within ±15% (floor
  for the minimum, ceil for the maximum), reasoning tokens span the quality's range. The documented worked example
  (`0.373875000`) is a test. Characters are Unicode code points, as Pixelforge counts them (probed: 4000 emoji are
  accepted, 4001 ASCII characters are not), in validation and in the UI counter alike.
- **Display**: cents, with the exact amount to nine decimals in a tooltip. Ranges round outward (minimum down,
  maximum up), so "you pay at most" is never understated. A positive amount below a cent shows as `< $0.01`, never as
  `$0.00`. A charge that hides fractions of a cent shows as `≈ $0.43`. Users see all-in prices only; the per token
  type breakdown includes the markup and is for display, the markup is applied once on the total.
- **Price changes**: the form sends back the maximum the user saw. If Pixelforge's rates went up in between, the
  server refuses with "Prices changed, review the new estimate" instead of storing a guarantee nobody saw.
- **Billing day**: `completed_at` is Pixelforge's completion time (UTC), the day `GET /v1/usage` bills on.
  `php artisan pixelforge:usage-check --days=7` compares our provider cost per UTC day with `GET /v1/usage` to the
  nanodollar, prints MATCH or DIFF for each day, and exits non-zero on a difference. The admin report shows the same
  comparison.

### Credit balances

**Available = ledger total − sum of maximum estimates for unfinished generations.** Waiting for a slot also reserves
credit. A failure frees the whole maximum; a success spends its charge and frees the rest. No hold or release rows:
the generation stops reserving at the same commit that records its final status and any charge.

`CreateGeneration` fetches pricing before it locks the user's row, then checks the balance and saves the reservation
in one transaction. Competing submits for that account wait their turn. `Credits::balance()` reads both sums in one
Postgres Read Committed snapshot so a concurrent success is counted as reserved or charged, never neither.

`credits:check` runs alongside the reconciler and alerts if any available balance is negative.

**Buy credits** opens a demo checkout with $5, $10 and $25 packs and no payment. It confirms the pack it added and
the new available balance. Retrying with the same purchase ID adds credit only once. With a real payment provider
the ledger entry would be written by its verified payment webhook.

Available rounds down to the cent, reserved rounds up, and both show exact amounts on focus or hover. **How your
balance works** under the balance explains the model and shows credit, reserved and available to the nanodollar, so
they add up exactly. If the maximum is unaffordable, Generate gives way to **Buy credits** and **Refresh balance**,
and the form says how much more credit it needs: the shown maximum minus the shown available, so the amounts on screen
add up and adding that much always covers it. The form keeps its options. **Refresh balance** picks up credit added
elsewhere, such as a top-up of the shared demo account. An idle tab also refreshes the balance and quote when it
regains focus. Neither polls.

Registration and the demo seeder grant $1.00 once. The migration appends an opening grant to make each existing
account's ledger total exactly $1.00, without changing historical charges. Unfinished generations from before
deploy still reserve their full maximum from that credit.

### Status only moves forward

```
waiting ─► submitting ─► queued ─► processing ─► succeeded
   │            │           └──────────┴───────► failed
   └────────────┴─► failed (Pixelforge rejected it, or provably never created it)
```

`FillPixelforgeSlots` moves rows from `waiting` to `submitting`. `GenerationLifecycle` handles later transitions. It
locks the row (`SELECT … FOR UPDATE`), only moves to a higher rank (`succeeded` and `failed` share the top rank, so
nothing leaves a final status), records the charge in the same transaction, and runs side effects only after commit.
The POST response, every webhook and every poll are parsed into the same `PixelforgeGeneration` snapshot and applied
the same way, so a duplicate, a reordering, or a poll that races a webhook all end in the same state.

### Three slots, shared by everyone

Pixelforge allows 3 queued or processing generations per account. `FillPixelforgeSlots` hands free slots to the
oldest waiting generations of all users, under a transaction-scoped Postgres advisory lock (it works behind a
transaction pooler). A new generation shows "Queued, waiting for a free slot" until it gets one. It runs after every
submit, after every final status, and every minute.

Pixelforge's own `429 concurrency_limit_exceeded` would also keep us at 3, so the local gate exists for the **request
budget**: 60 requests per minute per account, retries included. With `Retry-After: 5`, every waiting job polling for a
slot would cost 12 requests a minute; five of them would use up the budget that the local and the deployed app share.
With the gate, three slots turning over every 10 seconds imply about 18 creates per minute, plus retries, up to
three reconciler polls and at most ten usage checks from the admin report. This is an estimate, not a bound: instant
rejections free slots faster and other keys share the quota. Pixelforge's rate limit remains the backstop. History
polling uses our database, and estimates use cached public pricing. Concurrent requests on a cold cache can fetch
pricing more than once.

### Submitting

`SubmitGeneration` sends one generation that already holds a slot, with our id as the `Idempotency-Key`. Before
sending anything it sets `post_may_exist` with a conditional update (write-ahead): from then on Pixelforge may have
the generation, even if the worker dies or the `202` cannot be saved. If an expired job already abandoned the row,
the update affects zero rows and no POST is sent. A per-generation job lock (`WithoutOverlapping`, leased for at most
60 s) lets only one attempt send at a time, so one attempt never resets the flag another one set:

| Pixelforge answers                                                      | Meaning                                    | We do                                                                                                            |
| ----------------------------------------------------------------------- | ------------------------------------------ | ---------------------------------------------------------------------------------------------------------------- |
| `202` (including `Idempotent-Replayed`)                                 | it exists                                  | apply the snapshot                                                                                               |
| `429` rate or concurrency limit, `503 overloaded`                       | nothing created by this attempt, temporary | retry after the greater of `Retry-After` and exponential backoff; the backoff caps at 60 seconds, not the header |
| `400` content policy, `422` validation, `429` daily limit, `401`, `409` | this attempt was rejected                  | fail with a reason, in the same row-locked transaction, if no earlier POST may exist                             |
| timeout, connection error, undocumented `5xx`, unreadable body          | **unknown**: it may exist                  | leave `post_may_exist` set and retry with the same key                                                           |

The submission job expires after 10 minutes. A temporary rejection restores the flag to the value earlier attempts
left, so a series of known rejections can still end as a free failure. An unresolved row keeps its slot; the
reconciler sends the same key again after 15 minutes without updates. A later daily or concurrency limit rejection
says nothing about an earlier attempt. Only the same parameter rejections (`400 content_policy_violation` and
`422 validation_failed`) resolve that ambiguity without a replay or a webhook.

### Webhooks

- The route lives outside the `web` group (no session, cookies or CSRF); `VerifyPixelforgeSignature` checks the HMAC
  over the **raw body** with `hash_equals`, rejects timestamps more than 5 minutes away in either direction, and fails
  closed when no secret is configured. Anything else gets `400` and changes nothing.
- The event is processed synchronously in one short transaction: insert the event id into `webhook_events`
  (`insertOrIgnore`), and only if it is new, apply the snapshot. A `2xx` therefore means "committed". If applying fails,
  the transaction rolls back, the event id is forgotten, and Pixelforge's retry is processed normally.
- Duplicates are caught twice: by event id, and by the forward-only state (which also covers polls and idempotent
  replays, which have no event id). Two concurrent deliveries serialize on the event's primary key or on the row lock.
- A webhook that arrives before our POST returned is matched by `metadata.generation_id`; the later `202 queued` is a
  no-op. Unknown generations, `ping` and undocumented statuses get `204`. Another client on the same account
  tagging generations with non-UUID ids (seen live) is ignored safely.

### Lost webhooks, lost jobs, expiring images

`pixelforge:reconcile` runs every minute (`withoutOverlapping(5)->onOneServer()`). It polls `GET /v1/generations/{id}`
for queued or processing generations without news for 2 minutes, resends submissions whose job died (15 minutes),
retries image copies, and fills free slots. It logs a warning for generations still submitting an hour after they got
a slot (`claimed_at`: a revoked key, the daily quota after a lost response, or a replay that cannot be applied),
because each of them holds one of the three slots. It does not use `updated_at`, which every resend touches.

After success, `CopyGenerationImage` stores the PNG on the default disk (a private bucket in production), because
Pixelforge's signed URL expires after 24 hours. The browser always loads `GET /generations/{id}/image`, which checks
ownership and redirects to a short-lived URL of our copy, or to Pixelforge's URL until the copy exists. The URL in the
page never changes, so polling never reloads images.

### UX

One page. The form has a code-point counter, size and quality pickers, and up to four reference image URLs. Any change
marks the shown price as updating at once, then the panel refreshes 300 ms later: the range, a bold "You pay at most",
and a breakdown in plain words ("Your prompt", "Image (square, medium quality)", "Model thinking"). The breakdown labels
come from the options the server priced, with blank reference rows ignored. Each line is rounded outward on its own and
the total once, so lines need not add up; lines that cost nothing are hidden, a fixed sub-cent line reads "< $0.01",
and token counts and exact amounts sit in the tooltip. If pricing is unavailable, it says so and Generate stays disabled;
Generate is also disabled until the price matches the current form.

After a submit the form confirms "Queued · at most $0.09" and View scrolls to that generation. With unchanged settings,
the submit button says "Already submitted" and stays disabled. A separate "Use the same settings again" toggle makes another
paid image deliberate. On phones the price and Generate button are pinned to the bottom of the screen, and the new card
scrolls into view. After too many submissions in a minute the button counts down from the server's `Retry-After` and
re-enables itself.

History cards align to the top of their row. An in-flight card shows its steps (waiting for a slot, generating, done),
the elapsed time, and "Taking longer than usual. Still free if it fails." 45 seconds after it got a slot; screen readers
hear only outcomes ("2 images ready."), and animations stop when the user prefers reduced motion. A succeeded card shows
the image and actual charge ("capped at your quote" when the cap applied). A failed card shows the reason, a green
"Not charged" chip, and the next step that can work: **Edit prompt** for a declined prompt, **Edit request** for
rejected settings, the time until the daily limit resets, **Try again** after transient failures or a passed reset, or
"Temporarily unavailable" for app setup failures. Edit and retry buttons fill the form and quote it fresh; nothing is
created until the user presses Generate. An empty history offers three starter prompts that fill the form and show the
price at once.

### Admin report

`/admin/report` is for operators. For each UTC day and each user it shows what users were charged, the recorded
provider cost, and the profit, with day totals, per-user totals and a grand total. Opening it without dates redirects to
the last 30 days with both dates in the URL, so every later check covers the days on screen, even after midnight UTC.
Presets cover 7, 30 and 92 days.

- **One source of numbers**: `SpendReport` runs one aggregate over succeeded generations, grouped by the UTC day of
  Pixelforge's `completed_at` and by user. Within a request the table, the totals and our side of the comparison come
  from the same aggregate, and so does `pixelforge:usage-check`. Charged is `generations.charge_n` and profit is
  charge minus provider cost, as recorded: never 25% recomputed, because every charge was rounded up on its own and
  may be capped at its quote. A charge capped below its cost shows as a loss (`≈ −$0.07`).
- **Display**: cells show cents with the exact amount in a tooltip, like the rest of the app. Totals are summed in
  nanodollars and formatted once, so a column of rounded cells need not add up to its rounded total. Users are named
  by name and `#id`, never by email. Deleted accounts keep their money (`user_id` becomes null) and appear as one
  "Deleted users" row per day, so every total still adds up.
- **Checked against Pixelforge**: the comparison with `GET /v1/usage` loads in a second request (an Inertia deferred
  prop), so a slow or failing Pixelforge never holds back our numbers. While a slow check is pending the page says it
  is asking Pixelforge, then shows the verdict; a check that fails or is refused says "Not checked". That request, and
  every "Check again", also re-sends the report it compared, so the verdict always describes the numbers next to it
  ("our records as of …"). A new visit to the report cancels checks still loading, disables "Check again" until it
  finishes, and cancels any check left just before its own response is applied, so a late answer cannot bring an
  older table back. It lists each day with usage in exact nine-decimal amounts and the verdict. When a day differs and
  generations are in flight, it also shows how many: a count across all dates of submitting, queued and processing
  generations, not proof of the cause. Pixelforge can bill a successful generation before it shows up in our records,
  so a difference on a recent day can be temporary. A day only Pixelforge billed is listed with our side at zero.
  An answer without exactly one row for every requested day (a day left out or listed twice) is shown as unchecked,
  not as a match.
- **Request budget**: every usage request counts toward the 60 per minute that submissions and the reconciler share.
  The page reuses Pixelforge's last answer for up to 60 seconds, but only for the same range while our numbers for it
  are unchanged, so a reused answer can delay a verdict but never invent a difference. `UsageCheckBudget` admits at
  most 10 new requests in any 60 seconds, across all web workers. Like the slot gate, it decides and reserves in a
  short Postgres transaction holding an advisory lock, with its state in the database cache store on that same
  connection, so a slow worker cannot lose the lock halfway; failed requests count at Pixelforge too, so the slot is
  reserved before sending, and HTTP happens after the commit. If the lock is not free within two seconds, the check
  shows as unchecked. After a `429` (stored the same way) it sends nothing until `Retry-After` has passed. Storing
  that pause is best effort: if the lock is busy for two seconds it logs a warning and the pause is lost, so other
  workers may check sooner, still within the rolling cap; the provider request is never retried. When it refuses, the
  page shows our numbers and when to try again. The CLI always asks Pixelforge, without the cache or the cap, and
  reads our records only after the answer arrives, so a success recorded meanwhile is on both sides.
- **Range**: at most 92 days, the most one usage request covers. A longer range is refused with a message naming the
  limit: the form keeps what was typed and shows the message. A refused URL goes back to the report it came from, or
  to the last 30 days when it came from anywhere else, with the same message.

**Operator access** is a `users.is_operator` flag behind the `view-admin-report` gate. It is not fillable, so no
request can set it; `php artisan operator:grant {email}` (and `--revoke`) and the seeder do. A list of operator emails
in config was rejected: with open registration and unverified emails, anyone could register a listed address first.

**Browser history**: Inertia keeps each visited page's props in the browser history, which Back renders without a
request. `HandleInertiaRequests` encrypts the history of every page a signed-in user sees, whichever route renders
it, and every page a guest sees (login, register, password reset, two-factor challenge) clears the history, which
drops the key. Signing out always lands on such a page, so Back after signing out cannot show another user's prompts
or spend, even if another request rendered a guest page first; the logout link also clears it in the browser. The key
lives in the tab's `sessionStorage`, so this holds for the tab that signs out, not for other tabs already open, and
the encryption needs HTTPS or a loopback origin, which Web Crypto requires.

On the deployed app, the shared demo account is the operator, so reviewers open the report with the login above.
This is a deliberate simplification for the review: everyone with that login sees every user's spend (by name and
id). In production, operators would have their own accounts (or sign in through SSO) with two-factor
authentication, the report would be audit-logged, and the demo account would stay a plain customer.

### Seams for what comes next

- `GenerationStatusChanged` is dispatched after every committed change and already defines `broadcastOn()` and
  `broadcastAs()`. Moving from polling to Reverb: `php artisan install:broadcasting --reverb`, implement
  `ShouldBroadcast`, wrap the `generations` prop in `Inertia::live(...)`, pass `live: echo()` to `createInertiaApp`, and
  delete the `usePoll` block.
- `AnalyticsSink` (bound to `LogAnalyticsSink`) receives status changes and estimate overruns through the
  `RecordAnalytics` listener. A ClickHouse sink is a new class and a binding change; make the listener queued so webhooks
  stay fast. Postgres stays the money source of truth.
- **Admin report columns**: a column such as purchased credits is one property, one term in `SpendTotals::plus()` and
  one key in `toArray()`, a second aggregate folded into `SpendReport` with `plus()`, and one entry in `SPEND_COLUMNS`.
  The query over generations, the comparison, the controller and the gate stay as they are.

## Decisions and trade-offs

- **A local slot gate instead of relying on `429`**: costs one advisory lock and a `waiting` status; buys the request
  budget, FIFO fairness across users, and an honest "waiting for a free slot".
- **Webhooks processed synchronously**: a few statements inside the 10 s deadline; queueing would need the same durable
  write first, plus a delay. The slow part (image download) is queued.
- **Ambiguity never becomes a free failure**: the flag is committed before the POST, so a crash after sending or a
  write failure after a `202` cannot turn accepted work into a local failure at the deadline. The trade-off is that
  an unresolved submission can hold a slot and keep its credit reserved until Pixelforge answers. Submissions are
  also limited to ten per minute per user to protect the shared quota.
- **Price guarantee**: the user pays at most the quote; we absorb overruns. The same maximum is the amount reserved
  while the generation is in progress.
- **Rounding**: up to the nanodollar, once, on the total. Rounding to cents would break the 25% markup on cheap images.
- **Account deletion**: generations and ledger rows keep their money and lose the user (`nullOnDelete`), so the books
  and the usage match survive.
- **Demo data is real**: the seeder creates only the demo user. Demo generations are made through the deployed app, so
  their costs match Pixelforge's records; seeded fake rows would not.
- **History** shows the latest 50 generations; pagination is the obvious next step.
- **Email verification is off** (open registration, mail goes to the log).

## Deploy to Laravel Cloud

1. Create an application from this repository, region close to you, PHP 8.5.
2. Resources: a Serverless Postgres 18 database and an object storage bucket (private). Attach both to the
   environment; Cloud injects the `DB_*` and `AWS_*` variables. `league/flysystem-aws-s3-v3` is already required.
3. Environment variables: `FILESYSTEM_DISK` set to the bucket's disk, `QUEUE_CONNECTION=database`,
   `CACHE_STORE=database` (shared by web and worker: the submission lock and the scheduler locks live there),
   `MAIL_MAILER=log`, `PIXELFORGE_API_KEY` and `PIXELFORGE_WEBHOOK_SECRET` of a Pixelforge key used **only** by this
   deployment, `DEMO_USER_PASSWORD`, and `APP_MAINTENANCE_DRIVER=cache` with `APP_MAINTENANCE_STORE=database` (one
   maintenance flag for every instance and release, not a file on one server).
4. App compute: enable the **Scheduler** and add a background process `php artisan queue:work --timeout=45`. The
   worker's PHP needs the `pcntl` extension, otherwise job timeouts are not enforced; the timeout must stay below the
   60 s submission lock lease (the job itself sets 30 s). Keep the smallest cluster always on during the review (a cold
   start can miss the first webhook's deadline; it is retried, but the scheduler should keep running).
5. Deploy commands: `php artisan migrate --force`. On a fresh install, run `php artisan db:seed --force` once from the
   Cloud console: it creates the demo user and makes it an operator. On an existing deployment the migration leaves
   everyone a non-operator; grant the demo account with `php artisan operator:grant demo@pixelforge.test` (or any
   other account by email). Re-running the seeder resets the demo name and password and grants it again, even after
   `--revoke`.
6. In the Pixelforge dashboard, set the key's webhook URL to `https://<app>/webhooks/pixelforge` and press "Send test
   event" (expect `204`).
7. Sign in as the demo user and create the demo generations through the UI: `[succeed]` with reference images,
   `[fail]`, `[blocked]`, `[slow]`, `[duplicate]`, a Unicode prompt, and five at once to show the slot queue.
8. `php artisan pixelforge:usage-check` should print MATCH for every day, and `/admin/report` should say every day
   matches to the nanodollar.

### First deployment of balances

The old release admits generations without checking credit, so balances go live behind a write fence: maintenance
mode, kept in the database cache store so that every instance of every release sees the same flag. The flag only stops
new requests. Work the old release already admitted was never checked against a balance, so it is drained to zero
before the migration runs.

0. Set `APP_MAINTENANCE_DRIVER=cache` and `APP_MAINTENANCE_STORE=database` and redeploy the **current** release first.
   Otherwise the old release keeps its flag in a local file and goes on serving after step 1.
1. From the Cloud console, run `php artisan down --retry=60`. Then wait a minute: a request that passed the check just
   before the flag was set can still save a generation.
2. Drain, still from the console and still down. Artisan commands run in maintenance mode; only the queue worker needs
   `--force`. Repeat these about once a minute:

    ```sh
    php artisan queue:work database --stop-when-empty --force
    php artisan pixelforge:reconcile
    ```

    The worker sends the submissions still on the queue. The reconciler hands free slots to waiting generations and
    settles queued and processing ones by polling Pixelforge once they have had no update for 2 minutes, since webhooks
    get a 503 while the app is down. Continue until this returns 0:

    ```sql
    SELECT count(*) FROM generations WHERE status NOT IN ('succeeded', 'failed');
    ```

    If it does not reach 0 within a few minutes, abort with `php artisan up` and try again later. Never migrate with
    unfinished rows. A `[slow]` generation or Pixelforge being down can cause this, and so can a submission whose job
    died, which the reconciler resends only 15 minutes after its last attempt.

3. Merge, or deploy, the balances release. Its deploy command runs the migration, which opens every existing account.
   Wait until the deployment is finished and the old release is retired.
4. Run `php artisan credits:open`. It opens any account the migration missed and is safe to rerun: it skips accounts
   that have a grant and appends $1.00 minus the account's historical charges, without changing recorded amounts.
5. Verify that every account has an opening grant. This query should return no rows:

    ```sql
    SELECT id FROM users
    WHERE NOT EXISTS (
        SELECT 1 FROM ledger_entries WHERE user_id = users.id AND type = 'grant'
    );
    ```

6. Run `php artisan up`.

What the fence relies on:

- Cloud's default health checks do not request app routes, so maintenance mode does not fail the deployment.
- The background queue worker and the scheduler pause while the app is down, which is why the drain runs them by hand.
- Pixelforge retries a webhook that gets a 503 after 10s, 30s, 2m, 10m and 15m, about 27 minutes in all. A retry
  for a generation the drain already settled changes nothing: each event is applied once and status only moves forward.
- With nothing unfinished at the migration, every existing account opens with exactly $1.00 available.
- Admission also opens an account's grant itself, under the user lock and before reading the balance, when the grant is
  missing. No generation is admitted on an account without one, so a late `credits:open` can never offset a charge for
  work admitted under balances.

## Code map

| Path                                                                                         | Purpose                                                                      |
| -------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------- |
| `app/Pricing/{Pricing,PriceList,Estimate}`                                                   | Money formatting and pricing; typed `/v1/pricing`; the quoted range          |
| `app/Credits/{Credits,Balance}`                                                              | Available and reserved credit; grants and demo purchases                     |
| `app/Pixelforge/{PixelforgeClient,PixelforgeGeneration,PixelforgeError}`                     | The only HTTP boundary; the parsed generation object; error classification   |
| `app/Generations/GenerationLifecycle`                                                        | The only place a status changes: forward only, locked, charged once          |
| `app/Generations/{CreateGeneration,FillPixelforgeSlots,FailureReason}`                       | Quote and save; hand out the 3 slots; user copy for failures                 |
| `app/Jobs/{SubmitGeneration,CopyGenerationImage}`                                            | POST with capped waiting; keep our own PNG                                   |
| `app/Console/Commands/{ReconcileGenerations,CheckPixelforgeUsage,GrantOperator}`             | The every-minute fallback; the `/v1/usage` comparison; operator access       |
| `app/Console/Commands/OpenCreditBalances`                                                    | Catch up opening grants after the balances rollout                           |
| `app/Console/Commands/CheckCreditBalances`                                                   | Alert on negative available credit                                           |
| `app/Reports/{SpendReport,SpendTotals,UsageReconciliation,UsageCheckBudget}`                 | The report aggregate, money cells, `/v1/usage` comparison and request budget |
| `app/Http/Controllers/{GenerationController,PixelforgeWebhookController}`                    | The page, estimate, submit and image; the webhook                            |
| `app/Http/Controllers/PurchaseCreditsController`, `app/Http/Requests/PurchaseCreditsRequest` | Demo pack purchase and validation                                            |
| `app/Http/Controllers/AdminReportController`, `resources/js/pages/admin/Report.vue`          | The admin report page                                                        |
| `app/Http/Middleware/{VerifyPixelforgeSignature,ProtectDemoAccount}`                         | Webhook signatures; read-only demo settings                                  |
| `resources/js/pages/generations/Index.vue`, `resources/js/components/generations/*`          | The page, form, price panel and history cards                                |
| `resources/js/components/credits/{BalanceBar,BuyCreditsDialog}.vue`                          | Available and reserved credit, and demo checkout                             |
| `tests/Concurrency`                                                                          | Real parallel processes racing on one row and on the slots                   |
