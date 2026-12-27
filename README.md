# Oihana PHP API

![Oihana PHP API](https://raw.githubusercontent.com/BcommeBois/oihana-php-api/main/assets/images/oihana-php-api-logo-inline-512x160.png)

Foundation of a PHP REST API built on Slim 4 : authentication, authorization, security middlewares, configuration and
console tooling. Part of the **Oihana PHP** ecosystem.

[![CI](https://github.com/BcommeBois/oihana-php-api/actions/workflows/ci.yml/badge.svg)](https://github.com/BcommeBois/oihana-php-api/actions/workflows/ci.yml)
[![License](https://img.shields.io/packagist/l/oihana/php-api.svg?style=flat-square)](LICENSE)

## 📦 Installation

Requires [PHP 8.4+](https://php.net/releases/). Install via [Composer](https://getcomposer.org/) :

```bash
composer require oihana/php-api
```

The media library is a package of its own, [`oihana/php-medias`](https://github.com/BcommeBois/oihana-php-medias), installed with
this one.

## 🧪 Tests

```bash
composer test
```

Measure the test coverage (requires [Xdebug](https://xdebug.org/)) :

```bash
composer coverage:md
```

The summary is written to `build/coverage/COVERAGE.md`.

## 🧾 License

Licensed under the [Mozilla Public License 2.0 (MPL-2.0)](https://www.mozilla.org/en-US/MPL/2.0/).
