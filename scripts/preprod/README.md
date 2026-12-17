# Local Causette preproduction

Open [Causette preproduction](https://causette.localhost:39443) to review the selected ZIP on this workstation. The web port binds to the workstation's loopback interface. The database is reachable by the application over a private Unix socket. Use fictional accounts, messages and attachments here.

The local site uses its own self-signed certificate. The browser may ask you to confirm the connection to `causette.localhost`. Automated checks can verify the certificate using `output/preprod/localhost.crt`.

## Start or change the candidate

Start Docker Desktop. From the Causette checkout, run:

```powershell
node scripts/preprod.mjs start output/Causette-2.3.0.zip
```

Use the ZIP and its matching `.sha256` file from the package builder. The command uses the workstation's PHP CLI with its ZIP extension to verify the package before opening it. It prints the exact candidate name and digest. Run the same command with the path to the next ZIP to review a different candidate. Run `node scripts/preprod.mjs start` to reopen the selected one.

The first candidate opens the browser installer. The operator token and suggested local administrator sign-in are in `output/preprod/access.txt`, which is outside the package. Keep that file local. Later starts reuse the same database and private file storage. If an incoming candidate requires a schema update, review the update through the application's browser workflow. Use a copy of the preproduction data or an isolated fixture for migrations when you need to return to the previous schema.

## Operate the local site

```powershell
node scripts/preprod.mjs status
node scripts/preprod.mjs logs
node scripts/preprod.mjs stop
```

Stopping the environment keeps its database and uploaded files. Docker Desktop supplies the required local images `causette-f01-php-apache:8.5` and `mariadb:11.4` from its image cache. The start command uses those images without pulling them.

If a forcibly interrupted command leaves `output/preprod/operation.lock`, make sure no `preprod.mjs` command is still running before removing that lock file and retrying.

Use this environment for local review of the ZIP, including the installer, account settings, messages, Documents and the tours. The production deployment still follows the [shared-hosting installation](../../docs/install.md) and [maintenance](../../docs/maintenance.md) instructions. This local review does not exercise the hosting provider's web firewall, mail or settings.

The [Playwright smoke test](../../tests/preprod.browser.cjs) signs in with the local administrator, checks direct access to private storage, and opens both guides. Supply `CAUSETTE_PREPROD_ADMIN_USERNAME` and `CAUSETTE_PREPROD_ADMIN_PASSWORD` in the test process environment. For a fresh instance, also supply `CAUSETTE_PREPROD_BOOTSTRAP_TOKEN` to exercise browser installation. Set `CAUSETTE_PREPROD_ENABLE_DOCUMENTS=1` to enable and check Documents, or `CAUSETTE_PREPROD_REQUIRE_DOCUMENTS=1` to check that it is already enabled.
