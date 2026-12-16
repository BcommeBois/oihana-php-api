# Changelog

All notable changes to **oihana/php-api** are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- A ceiling of the request body per route : `MaxBodySize` and `MultipartBodyParsing` take a `routes` list, each
  route giving a path and its own `maxBytes`. A route covers its path and every path under it (`/uploads` covers
  `/uploads/42`, never `/uploadsX`), the most precise one wins, and a path no route covers keeps the general
  ceiling. A route badly written is ignored, so a mistake can never open a path wider than intended. Without
  `routes`, both middlewares behave as before. The rule lives in `maxBodyBytesFor()` (`oihana\api\helpers\http`).
- The foundation of a PHP REST API, extracted from an application where it was born : application bootstrap,
  middlewares, Zitadel authentication (PKCE and machine-to-machine), Casbin authorization, sessions, audit,
  configuration, mail, and the console commands that administer them.
- `oihana/php-m2m` is optional : only the three console commands that test the machine-to-machine access from
  the client side need it.
- A continuous integration on GitHub Actions : every push to `main` and every pull request validates `composer.json`
  and runs the test suite on PHP 8.4.
- `composer coverage` and `composer coverage:md`, which write the coverage report to `build/coverage/` (not committed).
  The suite counts 1,456 tests ; the coverage is **26.8 % of the lines** (4,689 / 17,503), 23.4 % of the methods and
  13.3 % of the classes. The end-to-end console commands (`commands/tests/**`), which run against a live API, make 41 %
  of the lines and are almost uncovered.
- Testing : the five tests of a trait name it with `CoversTrait` — `CoversClass` on a trait is refused by PHPUnit 13
  when the coverage is measured, and the run failed.
