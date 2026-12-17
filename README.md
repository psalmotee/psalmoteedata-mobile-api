# PsalmoteeData Mobile API

**Plugin version:** 0.15.8
**Minimum WordPress version:** 6.0  
**Minimum PHP version:** 7.4

The PsalmoteeData Mobile API exposes authenticated and public REST endpoints for the PsalmoteeData mobile application. It integrates with the existing WordPress and VTU Press installation.

## API base URL

```text
https://YOUR-DOMAIN/wp-json/psalmoteedata-mobile/v1
```

## Authentication

Protected endpoints require a bearer token:

```http
Authorization: Bearer YOUR_ACCESS_TOKEN
```

Tokens are generated using PHP's cryptographically secure `random_bytes()` function. Only a SHA-256 hash is stored in the database. Tokens have a maximum lifetime of 30 days, with an inactivity timeout of five minutes. A user can maintain separate sessions on multiple devices.

The login flow checks the WordPress user and corresponding VTU Press account, including the configured email-verification requirement. Password changes and password resets revoke existing sessions through WordPress hooks.

## Endpoint reference

### Public endpoints

| Method | Endpoint | Purpose |
|---|---|---|
| POST | `/register` | Register an account |
| GET | `/countries` | Retrieve enabled registration countries |
| GET | `/registration-config` | Retrieve registration configuration |
| POST | `/activate` | Activate an account |
| POST | `/resend-activation` | Resend an account activation email |
| POST | `/login` | Authenticate and issue an access token |
| GET | `/support` | Retrieve support contact configuration |
| GET | `/faqs` | Retrieve published FAQs |

### Authenticated endpoints

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/me` | Retrieve the current user's profile |
| GET | `/wallet` | Retrieve wallet balance |
| GET | `/wallet/history` | Retrieve wallet transaction history |
| GET | `/transactions` | Retrieve service transaction history |
| GET | `/virtual-accounts` | Retrieve the user's virtual accounts |
| POST | `/virtual-accounts/generate` | Generate virtual accounts |
| POST | `/airtime/quote` | Calculate an airtime quotation |
| POST | `/airtime/purchase` | Purchase airtime |
| GET | `/data/catalog` | Retrieve available data networks and service types |
| GET | `/data/plans` | Retrieve data plans |
| POST | `/data/quote` | Calculate a data quotation |
| POST | `/data/purchase` | Purchase a data plan |
| GET | `/notifications` | Retrieve user notifications |
| GET | `/notifications/unread-count` | Retrieve the unread notification count |
| POST | `/notifications/{id}/read` | Mark one notification as read |
| POST | `/notifications/read-all` | Mark all notifications as read |
| POST | `/heartbeat` | Refresh authenticated session activity |
| POST | `/logout` | Revoke the current access token |

The `{id}` segment in `/notifications/{id}/read` is the numeric notification ID.

## Code structure

The main plugin file is responsible for plugin initialization, WordPress hook registration, activation, REST route registration, and the standard REST response wrapper.

Feature callbacks and related methods are organized into PHP Traits under `includes/traits/`. Traits are composed into the existing `PsalmoteeData_Mobile_API` class. This keeps the existing callback names and shared class context while separating feature code into focused files.

| File | Responsibility |
|---|---|
| `trait-authentication.php` | Login, token/session handling, request authentication, heartbeat, logout, and password-change session revocation |
| `trait-user.php` | Registration, account profile, activation, and registration configuration |
| `trait-wallet.php` | Wallet balance and wallet history |
| `trait-transaction.php` | Service transaction history and transaction reference generation |
| `trait-virtual-accounts.php` | Virtual account retrieval and generation |
| `trait-airtime.php` | Airtime, quotations, and purchases |
| `trait-data.php` | Data catalog, plans, quotations, and purchases |
| `trait-notifications.php` | Notification schema, creation, monitoring, scheduled processing, and notification endpoints |
| `trait-support-faq.php` | Support configuration and FAQ post type, administration, ordering, and retrieval |

## Installation and update

1. Back up the WordPress files and database.
2. Upload the plugin ZIP through **WordPress Admin → Plugins → Add New Plugin → Upload Plugin**, or extract the plugin folder into `wp-content/plugins/`.
3. Activate the plugin, or replace the existing plugin files when updating.
4. Confirm the site is served over HTTPS.
5. Test the public and authenticated endpoints using a test account.

Do not delete the existing plugin or its database tables as part of a routine file update. The plugin uses WordPress activation and initialization hooks to manage its required tables and notification schema.

## Operational notes

- Use HTTPS for all requests containing credentials, PINs, or bearer tokens.
- Do not commit passwords, PINs, API secrets, or access tokens to source control.
- Test purchases with low-value transactions and a test account where possible.
- Airtime and data purchases continue to use the existing VTU Press transaction engine for provider execution, wallet handling, transaction records, refunds, and commissions.
- Notification monitoring uses WordPress scheduled events. Ensure the site's WordPress cron mechanism is functioning.
- Test plugin updates on a staging site before applying them to a production site.
