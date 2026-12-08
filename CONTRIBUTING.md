Contributing
============

`auditor-laravel` is an open source project. Contributions made by the community are welcome. Send us your ideas, code reviews, pull requests and feature requests to help us improve this project.

## Running Tests

Do not forget to provide unit tests when contributing to this project.
Run them with `composer test` (Orchestra Testbench, SQLite in memory), or in Docker on a given PHP version
with `make tests php=8.5` (`make help` lists the targets).

## Code Quality

Before submitting a pull request, please run the following checks locally:

```bash
composer cs-fix      # fix code style (PHP CS Fixer)
composer phpstan     # static analysis
# or run everything at once:
composer qa          # or make qa, in Docker
```
