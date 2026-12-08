# Schema-dumps

`mysql-schema.sql` en `sqlite_testing-schema.sql` bevatten het schema (en de migratiegeschiedenis) van de oudere migraties, zodat een verse installatie ze in één keer laadt en daarna alleen de migraties in `database/migrations` draait. Een bestaande database draait gewoon de migraties die nog ontbreken.

Opnieuw maken, nadat je oudere migraties hebt samengevoegd: draai de migraties tegen een lege database en voer `php artisan schema:dump` uit (voor SQLite: `--database=sqlite_testing` tegen een bestandsdatabase). Verwijder daarna alleen migraties die op elke installatie al gedraaid zijn.
