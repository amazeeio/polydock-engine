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

## Settings

| Variable | Default | Purpose |
|---|---|---|
| `POLYDOCK_REGISTER_REQUIRE_TOKEN` | `true` | Set to `false` to accept requests without a token, as before. |
