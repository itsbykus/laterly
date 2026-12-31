# Contributing

Open an issue before starting on a large change so we can discuss it. For vulnerabilities, see [SECURITY.md](SECURITY.md).

## Rules

- Do not add a framework, Composer package, npm, build step, CDN or tracking code.
- The interface, emails and error messages are in Turkish. Names in the code are in English.
- Tests use only `example.com` addresses and throwaway keys.
- Never write the text of a letter to a log, an error message or an API response.
- If you change what data is collected or how long it is kept, update the privacy notice in `public/index.html` as well.

## Schema changes

Add a new number to the `MIGRATIONS` list in `src/db.php`, and never edit a migration that has been released. During a deploy, the old and new versions briefly use the same database, so each migration must stay compatible with the previous version. Add the new column first, and remove the old one only in a later release.

## Before opening a pull request

```sh
docker compose exec app php tests/run.php
bash tests/docker.sh
bash tests/secrets.sh
```

Contributions are published under the AGPL-3.0 license.
