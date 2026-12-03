# Development

## PHPUnit

Run the unit suite from the app root:

```powershell
phpunit --configuration phpunit.xml.dist --testsuite unit
```

In an installation, the host provides PHPUnit through `vendor/bin` on `PATH`.
If it is not on `PATH`, use the host's Composer launcher directly:

```powershell
..\..\bin\phpunit.bat --configuration phpunit.xml.dist --testsuite unit --filter SwaggerUiFacadeTest
```

For standalone development, install this app's Composer development dependencies
and use its own Composer PHPUnit launcher. The bootstrap supports both layouts.

The Swagger UI tests use in-memory HTTP transports. They cover anonymous loading,
retrying through the configured connection, inlining protected definitions, and
propagating errors. The connections-page workflow still needs a running installation
with a configured connection.
