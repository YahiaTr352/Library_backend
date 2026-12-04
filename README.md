# Library Backend

Laravel 12 backend. Local development uses PHP 8.2 or newer, Composer, the PHP PDO MySQL extension, and a MySQL-compatible server.

## First-time setup

Start MySQL or MariaDB and create the database.

```sql
CREATE DATABASE IF NOT EXISTS library_backend CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

The example environment uses `127.0.0.1:3306` and the local XAMPP `root` account. To use a different account or server, copy `.env.example` to `.env` and set the `DB_*` values before running setup.

```sh
composer setup
```

Setup creates the local environment if needed and runs the migrations against the configured database. The automated tests use a separate in-memory SQLite database and require the PHP PDO SQLite extension.

## Run locally

```sh
php artisan serve
```

The server defaults to `http://127.0.0.1:8000`. `GET /` returns the application name as JSON and `GET /up` checks that Laravel can boot. Define API routes in `routes/api.php` under the automatic `/api` prefix.

## Authentication API

Send JSON with `Content-Type: application/json` and `Accept: application/json`.

Authentication errors return a JSON object with a `message` field.

### Register

`POST /api/register`

```json
{
  "full_name": "Example User",
  "father_name": "Example Father",
  "surname": "Example Family",
  "residence": "دمشق",
  "phone": "+12025550123",
  "birth_date": "1999-04-01",
  "password": "Example-password-45",
  "password_confirmation": "Example-password-45"
}
```

Use an international phone number with a leading `+` and no spaces. The date also accepts `YYYY/MM/DD`. The password must be at least 8 characters and at most 72 bytes.

`200` means TextBee accepted the verification SMS for sending. The code is valid for 5 minutes and allows up to 5 attempts. `400` means the registration data is invalid or the phone number is already registered. `503` means the gateway is unavailable.

### Resend OTP

`POST /api/resend-otp` with `{"phone":"+12025550123"}`. It replaces the code immediately, gives it a fresh 5-minute lifetime, and resets the attempt counter. It returns `200` when TextBee accepts the SMS, `400` for invalid input or a concurrent change to the pending registration, `404` if the phone has no pending registration, and `503` if SMS sending is unavailable. The `resend_after` field in a successful register or resend response is `0`.

### Registration governorates

`GET /api/governorates` returns `200` and a `data` array with the 14 Syrian governorate names in Arabic. Show these names in the residence dropdown and send the selected name as `residence` in the registration request.

### Verify OTP

`POST /api/verify-otp` with `{"phone":"+12025550123","otp":"0123"}`. Send the four-digit code as a string so leading zeros are preserved. A successful verification completes account creation and returns `200`. Invalid input and an incorrect, expired, exhausted, or already used code return `400`.

### Log in

`POST /api/login` with `{"phone":"+12025550123","password":"Example-password-45"}`. A successful login returns a Sanctum `token`, `token_type` of `Bearer`, and `expires_at`. Use `Authorization: Bearer <token>` for routes protected by `auth:sanctum`. Tokens expire after 30 days. Invalid input, incorrect credentials, or a phone awaiting verification return `400`.

### Configure TextBee

Connect the TextBee Android app to a TextBee account with a verified email. Grant the app SMS permission and keep the phone online with a SIM that can send SMS. In the server's local `.env`, set:

```dotenv
TEXTBEE_API_KEY=
TEXTBEE_DEVICE_ID=
```

The API key is required for sending. Set the device ID from the TextBee Devices panel to select a specific phone. Leaving the device ID blank lets TextBee pick the default device. Run `php artisan config:clear` after changing the values if configuration was cached.

## Tests

```sh
php artisan test
```
