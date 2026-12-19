# CrewWeaver

## Startup

Requires Docker Compose and an OIDC provider.

Copy `.env.example` to `.env`. Set the database passwords, `APP_KEY`, `APP_URL`, and OIDC settings. Register `OIDC_REDIRECT_URI` with your provider and set `OIDC_BOOTSTRAP_ISSUER` and `OIDC_BOOTSTRAP_SUBJECT` for the first administrator.

```sh
docker compose build web
docker compose up -d --wait db
docker compose run --rm web php bin/migrate.php
docker compose up -d web
```

Open the configured `APP_URL`. Docker Compose publishes port `20123` by default.

## Upgrades

After updating the source, rebuild the web image and run the database migrations.

```sh
docker compose build web
docker compose run --rm web php bin/migrate.php
docker compose up -d web
```
