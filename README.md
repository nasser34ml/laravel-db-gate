# Laravel DB Gate

Lets an AI agent investigate your data safely. The agent gets a REST API and an MCP server. You decide what it can see, for how long, and you can read back everything it did.

- **Read only.** The agent uses a database user that can only `SELECT` a few masked views.
- **Masked by the database.** Hidden values never leave MySQL, whatever SQL the agent writes.
- **A person opens every investigation**, with a purpose, a time limit and, if you want, a 2FA code.
- **Everything is recorded:** the query, the values and the exact result the agent received, encrypted.
- **No second database.** The masked views live next to your tables.

Works with Laravel 12.41.1+ and 13, PHP 8.3+, MySQL 8 and 9, and MariaDB, with one database or `stancl/tenancy`.

> Version 0.1 reads only. Writes with human approval are planned and not included yet.

## How it works

```text
 Agent (Claude Code, Cursor, your bot)
   |  bearer token, does nothing without an open investigation
   v
 DB Gate: checks person, scope, limits, SQL ----> records the call (encrypted)
   |  read-only database user
   v
 Masked views  dbg_support_orders, dbg_engineer_orders ...
   |
   v
 Your real tables (the agent's user has no access to them)
```

There are two profiles, and you can add your own:

| Profile | Can read | How |
|---|---|---|
| `support` | One record and the records linked to it | Structured queries |
| `engineer` | All published rows of one tenant | Structured queries and raw `SELECT` |

## Install

### 1. Add the package

It is in a private repository, so point Composer to it first. You need read access to it on GitHub:

```bash
composer config repositories.db-gate vcs git@github.com:nasser34ml/laravel-db-gate.git
composer require 34ml/laravel-db-gate:^0.1 laravel/mcp
```

To work on the package and an app at the same time, use a folder instead: `composer config repositories.db-gate path ../laravel-db-gate`, then require `34ml/laravel-db-gate:@dev`.

`laravel/mcp` is optional. Without it you get the REST API only.

### 2. Publish and migrate

```bash
php artisan db-gate:install
php artisan migrate
```

Agent tokens use [Laravel Sanctum](https://laravel.com/docs/sanctum). If your app does not have it yet, run this **before** `migrate`:

```bash
php artisan vendor:publish --provider="Laravel\Sanctum\SanctumServiceProvider"
```

and add its trait to your user model:

```php
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens;
}
```

### 3. Say what the agent may see

Ask for a first suggestion. It looks at column names and types, never at your rows:

```bash
php artisan db-gate:classify orders payments
```

Check it, then put it in `config/db-gate.php` under `resources`:

```php
'resources' => [
    'orders' => [
        'table' => 'orders',
        'description' => 'Customer orders',
        'root' => true,            // a support investigation may start from an order
        'soft_deletes' => true,
        'fields' => [
            'id' => 'internal',    // used to link records, never shown
            'status' => [
                'rule' => 'clear',
                'allow' => ['filter', 'group'],
                'values' => ['pending' => 'Waiting for payment', 'paid' => 'Money received'],
            ],
            'total' => 'clear',
            'created_at' => ['rule' => 'clear', 'allow' => ['range', 'sort']],
            'customer_email' => ['rule' => 'partial', 'mask' => 'initial'],
        ],
        'relations' => [
            'payments' => ['resource' => 'payments', 'local' => 'id', 'foreign' => 'order_id'],
        ],
    ],
    'payments' => [
        'table' => 'payments',
        'fields' => [
            'id' => 'internal',
            'order_id' => 'internal',
            'status' => ['rule' => 'clear', 'allow' => ['filter', 'group']],
            'failure_code' => ['rule' => 'clear', 'allow' => ['filter', 'group']],
        ],
    ],
],
```

**A column you do not list does not exist for the agent.** New columns from later migrations stay out too.

Watch out for columns that look harmless but **open something**, such as a `ref` or `uuid` used in a public link. Anyone who reads one can open the page. `classify` leaves them out and tells you why.

| Rule | The agent sees |
|---|---|
| `clear` | The real value |
| `partial` | Part of it. `mask`: `initial` (`a***`), `last2`, `last4`, `email_domain`, `year` |
| `hidden` | `[hidden]` |
| `internal` | Nothing. It only links records |

`allow` says what the agent may do with a clear field: `filter` (`=`, `!=`, `in`, `null`), `range` (`<`, `>`, `between`), `sort`, `group`.

Other options of a resource:

- `profiles`: `['support']` to publish it for some profiles only.
- `where`: fixed conditions, for example `['subject_type' => 'App\\Models\\Order']` for a morph table.
- `key`: the primary key, if it is not `id`.
- `tenant_column`: see [Tenants](#tenants).

Profiles with raw SQL get only the `clear` fields, because SQL can filter and combine everything in a view. A relation whose columns are `internal` is not available there. Make an id `clear` if engineers need to join on it.

### 4. Create the views and the read-only user

Set the reader's name and password in `.env`:

```dotenv
DB_GATE_READER_USERNAME=db_gate_reader
DB_GATE_READER_PASSWORD=a-long-random-password
```

Create the user once, as a database administrator. Replace `%` with your app server's address if you can:

```sql
CREATE USER 'db_gate_reader'@'%' IDENTIFIED BY 'a-long-random-password';
```

Look at the SQL first, then create the views. They are created with your app's normal database user, which needs the `CREATE VIEW` privilege:

```bash
php artisan db-gate:views            # prints the views and the grants
php artisan db-gate:views --apply    # creates the views
```

Run the printed `GRANT` lines as an administrator. If your app's user is allowed to grant, use `--apply --grant` instead. Give the reader nothing else.

For a stronger split, create a second user for engineers and set `DB_GATE_ENGINEER_USERNAME` and `DB_GATE_ENGINEER_PASSWORD`.

### 5. Say who may use it

Until you define these three gates, nobody has access. In `AppServiceProvider::boot()`:

```php
use Illuminate\Support\Facades\Gate;
use ThirtyFourML\DbGate\InvestigationRequest;

// May open the DB Gate page and create agent tokens
Gate::define('db-gate.console', fn (User $user) => $user->is_staff);

// May start this investigation. Asked again on every call of the agent.
Gate::define('db-gate.open', function (User $user, InvestigationRequest $request) {
    return match ($request->profile) {
        'support' => $user->can('view', Order::findOrFail($request->key)),
        'engineer' => $user->is_engineer,
        default => false,
    };
});

// May read every recorded call and its result
Gate::define('db-gate.review', fn (User $user) => $user->is_admin);
```

### 6. Turn it on and check it

```dotenv
DB_GATE_ENABLED=true
```

```bash
php artisan db-gate:doctor
```

The doctor connects as the reader and proves that it can read the views, **cannot** read the real tables, and has no other privilege. It exits with code 1 if something is unsafe, so run it after every deploy. Add `-v` to see every check.

## Use it

1. Open `/db-gate` in your app and sign in. Create an agent token.
2. Connect your agent. For Claude Code:

   ```bash
   claude mcp add my-app --transport http https://your-app.test/db-gate/mcp \
     --header "Authorization: Bearer YOUR-TOKEN"
   ```

3. On the same page, start an investigation: profile, record, purpose and 2FA code.
4. Ask your agent: *"Why is this order still pending?"*

The token can stay in your agent's settings. It can do nothing until you open an investigation, and stops when it ends. Never give a 2FA code to the agent.

You can link straight to the form from your admin panel:

```php
route('db-gate.console', ['profile' => 'support', 'resource' => 'orders', 'key' => $order->id])
```

The page uses your app's `web` and `auth` middleware. Change that in `routes.console_middleware`, for example `['web', 'auth:admin']`.

**No login page where `/db-gate` lives?** That is common on the central domain of a multi-tenant app. Set `DB_GATE_LOGIN=true` and the package shows its own sign-in page. Choose the guard with `DB_GATE_LOGIN_GUARD`. People who use 2FA must enter their code there too.

## 2FA

On by default for both profiles. Set `DB_GATE_2FA=false` to turn it off, or change `two_factor` for one profile.

It uses the authenticator app the person already set up with **Laravel Fortify** or **Filament Breezy**, so nobody enrols twice. A code works once, and there are 5 attempts per minute.

If your app has no 2FA, set it up for a person from the terminal and add the secret it prints to their authenticator app:

```bash
php artisan db-gate:two-factor person@example.com
```

For another 2FA system, implement `TwoFactorVerifier` and set it in `two_factor.verifier`.

## What is recorded

Every call, including refused ones: person, token, investigation, tenant, IP, time, the full query with its values, and the exact masked result. Opening an investigation and viewing a stored result are recorded too. **If a call cannot be recorded, it is not answered.**

People with `db-gate.review` read it at `/db-gate/calls`.

- The query and the result are encrypted and deleted after **14 days**.
- Who, when, which resources, the row count and the query without its values are deleted after **90 days**.

Change this in `recording`. Clean-up runs daily through Laravel's scheduler. Set `DB_GATE_RECORD_KEY` to encrypt records with their own key (`php artisan key:generate --show` prints one). Failed logins are limited but not recorded.

## Tenants

**One database per tenant with `stancl/tenancy`:** set this in the config:

```php
'tenant_resolver' => ThirtyFourML\DbGate\Tenancy\StanclTenantResolver::class,
```

- Serve `/db-gate` from your **central** domain (`DB_GATE_DOMAIN`), with central users. It never switches the app into a tenant.
- `db-gate:views` and `db-gate:doctor` run for every tenant. Use `--tenant=ID` for one.
- Run `db-gate:views --apply` after `tenants:migrate`, and after you create a tenant. New views need their grants as well.

**All tenants in the same tables:** set `tenant_column` on each resource. The tenant of the investigation is then added to every query. Such resources cannot be used in a raw SQL profile, so give them `'profiles' => ['support']`.

For anything else, implement `TenantResolver`.

## Ready-made investigations

For questions people ask often, write the query once:

```php
use ThirtyFourML\DbGate\Named\NamedContext;
use ThirtyFourML\DbGate\Named\NamedInvestigation;

class FailedPayments implements NamedInvestigation
{
    public function name(): string { return 'failed_payments'; }

    public function description(): string { return 'Failed payments since a day, per reason'; }

    public function profiles(): array { return ['engineer']; }

    public function rules(): array { return ['since' => 'required|date_format:Y-m-d']; }

    public function run(NamedContext $context, array $input): array
    {
        return $context->query('payments')
            ->where('status', 'failed')->where('created_at', '>=', $input['since'])
            ->groupBy('failure_code')->selectRaw('failure_code, COUNT(*) AS total')
            ->get()->all();
    }
}
```

Add the class to `named` in the config. It can only use fields that are in the view of that profile.

## API

All calls need `Authorization: Bearer TOKEN`. If several investigations are open, add `X-DbGate-Investigation: ID`.

| REST | MCP tool | Does |
|---|---|---|
| `GET /db-gate/v1/schema` | `db_schema` | What can be read, time zone, time left |
| `GET /db-gate/v1/schema/{resource}` | `db_describe` | Fields, masks and relations |
| `POST /db-gate/v1/query` | `db_query` | Structured query |
| `POST /db-gate/v1/sql` | `db_sql` | One `SELECT`, if the profile allows SQL |
| `POST /db-gate/v1/validate` | `db_validate` | Check a query without reading rows |
| `GET /db-gate/v1/investigations` | `db_named` | List ready-made investigations |
| `POST /db-gate/v1/investigations/{name}/run` | `db_run_named` | Run one |

```json
{
  "resource": "orders",
  "select": ["status", "customer_email"],
  "include": [{"relation": "payments", "select": ["status", "failure_code"], "limit": 5}]
}
```

Each row has a `row_ref`. To go further, send it back with a relation:

```json
{"from_ref": "row_5f0c...", "relation": "payments", "filters": [{"field": "status", "op": "=", "value": "failed"}]}
```

To count: `{"resource": "payments", "aggregate": {"count": true, "group_by": ["failure_code"]}}`

Raw SQL uses the `sql_name` from the schema, `?` for values and single quotes for text. No comments:

```json
{"sql": "SELECT status, COUNT(*) AS n FROM dbg_engineer_orders WHERE created_at >= ? GROUP BY status", "bindings": ["2026-12-30"]}
```

A refusal has a code and a hint the agent can act on: `{"error": "field_unavailable", "hint": "..."}`.

## Commands

| Command | Does |
|---|---|
| `db-gate:install` | Publishes the config and the migration |
| `db-gate:classify orders` | Suggests rules for a table |
| `db-gate:views` | Prints the views and grants. `--apply` creates the views |
| `db-gate:doctor` | Checks that the setup is safe |
| `db-gate:token 1 "My laptop"` | Creates an agent token for user 1 |
| `db-gate:two-factor me@example.com` | Sets up 2FA for a person whose app has none |
| `db-gate:open` | Opens an investigation from the terminal |
| `db-gate:prune` | Deletes old records |
| `db-gate:stop` | **Emergency:** closes every open investigation |

## On every deploy

```bash
php artisan migrate --force
php artisan db-gate:views --apply
php artisan db-gate:doctor
```

If a rule changes and the views were not rebuilt, the package refuses to read (`views_outdated`) until they are. Investigations that were open before the change must be opened again.

## Before production

- Use a cache that all servers share and that supports locks, such as Redis or the database. Limits depend on it.
- Use HTTPS, and limit the reader's host to your app servers.
- **Check your logger and error tracker.** Many copy the whole request body into logs, and with it the agent's query. Leave out `db-gate/*`. The package keeps its own encrypted record.
- Everything an agent reads goes to its AI provider. Check that your contracts and privacy rules allow it.
- MariaDB may give every user access to databases named `test`. The doctor reports it; `mariadb-secure-installation` removes it.
- Rebuild the views after `migrate:fresh`, or run it with `--drop-views`.

## Limits you should know

- `clear` fields can identify a person when combined, such as birth date and city.
- Row counts show that something exists.
- The final text scan (emails, tokens, keys) is only a backup. Do not publish free-text columns because of it.
- In the `support` profile, the database hides fields but the package limits the rows to one record. The reader user itself can read every row of the masked views.
- With `stancl/tenancy`, one reader user serves all tenants. The package refuses SQL that names another database, but the database itself would allow the reader to read the masked views of every tenant.
- An agent with a shell on your server or your `.env` file does not need this package to reach your data. Keep them apart.

## If something does not work

| Message | Do this |
|---|---|
| `404` on `/db-gate` | Set `DB_GATE_ENABLED=true`, then `php artisan config:clear` and `route:clear` |
| `unauthenticated` | The token is wrong, expired, or a normal app token. Create one on the DB Gate page |
| `no_investigation` | Start one at `/db-gate` |
| `reader_not_configured` | Step 4: username and password in `.env` |
| `views_outdated` | `php artisan db-gate:views --apply`, then run the grants |
| `two_factor_not_set_up` | Turn on 2FA for your account in your app, or run `db-gate:two-factor` |
| `permissions` table not found | Your user model uses `spatie/laravel-permission`, but its tables are not in the central database. Use a small user model without `HasRoles` on its own guard, and set it in `routes.login_guard` |
| `choose_investigation` | Several are open. Close the ones you do not need, or send the id from the message |
| `database_unavailable` | `php artisan db-gate:doctor` shows which connection fails |

To try it on your own machine without a database user, set `DB_GATE_ALLOW_APP_USER=true`. It works for `support` only, and the doctor fails in production.

## Develop

The tests need a real MySQL or MariaDB server. They create and drop databases and users named `db_gate_test*`:

```bash
composer install
DB_GATE_TEST_PORT=3306 DB_GATE_TEST_USERNAME=root DB_GATE_TEST_PASSWORD=secret composer test
```
