# Laravel integration

The Laravel integration is optional. It is not required to use the core Sage Intacct REST client.

Register the service provider when package discovery is not enabled:

```php
Dprmc\SageIntacctRestApi\Laravel\SageIntacctServiceProvider::class,
```

The integration supplies:

- `SageOAuthToken`, `SageReportRun`, and `SageReportRecord` Eloquent models.
- `EloquentTokenStore` for persisting OAuth tokens through the core `TokenStore` contract.
- Repositories for read operations.
- Writers for explicit token and report-run/record writes.
- Migrations and MySQL 8 SQL scripts in the package root.
- A published `sage-intacct.php` configuration file and container bindings for the
  OAuth configuration, token provider, and REST client.

The OAuth token model uses Laravel's encrypted casts for access and refresh tokens. The application must still protect its `APP_KEY` and database backups.

The report record table intentionally stores both the source payload and an optional normalized payload. Application-specific FIMS mappings should be implemented by the consuming Laravel application or a separate integration layer rather than hidden inside the generic package.

For an interactive connection, configure SAGE_GRANT_TYPE=authorization_code and
SAGE_REDIRECT_URI with the exact callback registered in Sage. The Laravel provider
defaults to offline_access for this grant. Use authorizationUrl() with one-time
session state, then exchangeAuthorizationCode() in the validated callback. The
provider stores the tokens and refreshes them on demand. Configure an atomic
lock-capable Laravel cache store shared by processes that use the same token.
Client credentials remains the default for existing consumers.

Object writes are disabled by default in the Laravel configuration. Set
`SAGE_ALLOW_WRITES=true` only after the Sage application, permissions, mappings,
and approval workflow have been verified.
