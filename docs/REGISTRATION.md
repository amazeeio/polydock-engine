# Remote registration

Trial signups reach Polydock in two ways:

- **Hosted forms** (`/f/{slug}`): protected by reCAPTCHA. No token needed.
- **`POST /api/register`**: for partner servers. Needs an API token.

## Connect an integration

1. In the admin panel, open **Users > API Tokens** and select **Create Token**.
2. Name the token after the integration, for example `aws-marketplace`. This
   name is shown as the source of each signup.
3. Select only the `registrations.create` ability.
4. Give the token to the integration. It is shown once.

Create one token per integration. If one leaks, revoke it without affecting the
others.

The integration sends the token from its server, never from a browser:

```bash
curl -X POST https://<polydock-host>/api/register \
  -H "Authorization: Bearer <token>" \
  -H "Content-Type: application/json" \
  -d '{"email": "...", "first_name": "...", ...}'
```

A missing or invalid token returns `401`. A token without the ability returns
`403`. `GET /api/register/{uuid}` needs no token.

## Caps and held signups

To protect the shared clusters, Polydock limits how many trials signups can
create. Extra signups are **held**, not lost. A signup is held when:

- a super admin paused signups in **System > Settings**
- the system-wide daily or weekly cap is reached
- the integration's own cap is reached (set it with **Signup caps** on the token)
- it looks like a repeat: a different email with the same name, or an email that
  differs only in digits, dots or a `+tag`
- its token was revoked before it was processed

Caps count trials created by signups in the last 24 hours and 7 days. Instances
created through `POST /api/instance` do not count. They have their own cap per API token:
requests over it get `429` with a `Retry-After` header, and Slack gets an alert.

Slack gets one alert per reason and source every 6 hours.

Signups held by a cap or a pause are retried every hour, oldest first. Repeats and revoked
tokens wait for an admin: open **Users > Remote Registrations**, filter by
**Held for review**, then select **Approve** or **Reject**. Approving ignores the
caps.

### What the integration sees

`GET /api/register/{uuid}` keeps returning `"status": "pending"` with:

```json
{
  "result_data": {
    "result_type": "trial_delayed",
    "message": "Thanks for signing up. We are receiving more requests than usual, ..."
  }
}
```

When `result_type` is `trial_delayed`, show the message to the person and stop
frequent polling. Polydock emails them when the trial is ready.

## Settings

A super admin can pause signups and change the caps and the repeat check in **System >
Settings**. Changes apply at once, without a deployment, and go in the audit log.
A limit left empty there uses the variable below. After a change to a variable,
redeploy.

| Variable | Default | Purpose |
|---|---|---|
| `POLYDOCK_REGISTER_REQUIRE_TOKEN` | `true` | Set to `false` to accept requests without a token, as before. |
| `POLYDOCK_REGISTRATION_DAILY_CAP` | `10` | Trials per 24 hours. `0` is unlimited. |
| `POLYDOCK_REGISTRATION_WEEKLY_CAP` | `25` | Trials per 7 days. `0` is unlimited. |
| `POLYDOCK_REGISTRATION_LOOKALIKE_DAYS` | `30` | How far back to look for repeats. `0` turns the check off. |
| `POLYDOCK_REGISTRATION_API_INSTANCE_DAILY_CAP` | `50` | Instances one API token may create through `POST /api/instance` in 24 hours. `0` is unlimited. |
| `SLACK_ALERT_WEBHOOK` | none | Where alerts are sent. |
