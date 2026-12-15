<p align="center">
  <a href="https://github.com/pushery/ai-content-marking-for-laravel">
    <img src="https://raw.githubusercontent.com/pushery/ai-content-marking-for-laravel/main/art/header.png" alt="AI Content Marking for Laravel" width="100%">
  </a>
</p>

# AI Content Marking for Laravel

[![Latest Version](https://img.shields.io/packagist/v/pushery/ai-content-marking-for-laravel.svg)](https://packagist.org/packages/pushery/ai-content-marking-for-laravel)
[![PHP Version](https://img.shields.io/packagist/dependency-v/pushery/ai-content-marking-for-laravel/php.svg)](https://packagist.org/packages/pushery/ai-content-marking-for-laravel)
[![Laravel Versions](https://badge.laravel.cloud/badge/pushery/ai-content-marking-for-laravel?style=flat)](https://packagist.org/packages/pushery/ai-content-marking-for-laravel)
[![License](https://img.shields.io/packagist/l/pushery/ai-content-marking-for-laravel.svg)](LICENSE)

[![Tests: Pest 5](https://img.shields.io/badge/tests-Pest%205-8BC34A.svg)](https://pestphp.com)
![Coverage: 100%](https://img.shields.io/badge/coverage-100%25-brightgreen.svg)
![Type coverage: 100%](https://img.shields.io/badge/types-100%25-brightgreen.svg)
[![PHPStan: level 10](https://img.shields.io/badge/PHPStan-10-blue.svg)](https://phpstan.org)
[![Code style: Pint](https://img.shields.io/badge/code%20style-pint-orange.svg)](https://laravel.com/docs/pint)

Marks content made with generative AI in Laravel: machine-readable markers in the text it delivers and the images it stores, and a notice you place for readers.

## Documentation

**Full documentation at
[docs.pushery.com/ai-content-marking-for-laravel](https://docs.pushery.com/ai-content-marking-for-laravel/).**
This README is the quick start; the guides and the configuration reference live there.

## Requirements

- PHP 8.4+ (tested on 8.4.27, 8.5.x and 8.6.x)
- Laravel 13+
- The `imagick` PHP extension
- `spatie/laravel-medialibrary` 11, which the package extends

Tested on PostgreSQL 18.7 and MySQL 8.4.13, the databases Laravel Cloud runs (serverless Postgres
and MySQL 8.4 LTS). The fast suite runs on SQLite.

Tested on the floor of the declared PHP range, because a `>=` promise is only proven
by running on the boundary, and on the minor versions above it, so the range above the
floor is exercised here rather than first by a consumer. The patch named for the floor is
the one the tests run on, and a newer patch of that minor is covered by the same promise.

## Installation

```bash
composer require pushery/ai-content-marking-for-laravel
```

The service provider is registered automatically through package discovery.

## Configuration

Publish the configuration file:

```bash
php artisan vendor:publish --tag=ai-content-marking-config
```

This writes `config/ai-content-marking.php`, where every option is documented inline.

The package ships no migrations and no routes.

To change the package's views or its translations, publish them and edit the copies:

```bash
php artisan vendor:publish --tag=ai-content-marking-views
php artisan vendor:publish --tag=ai-content-marking-lang
```

The views land in `resources/views/vendor/ai-content-marking` and the translations in
`lang/vendor/ai-content-marking`, where Laravel reads them before the package's own.
`--tag=ai-content-marking` publishes the configuration, the views and the translations at once.

## Usage

Wrap the text a model returns in a `MarkedText`, and give each place you deliver it the form it
needs:

```php
use Pushery\AiContentMarking\MarkedText;

$modelOutput = 'A solid oak table that seats six.'; // the text a model wrote

$description = MarkedText::generated($modelOutput, generator: 'Amazon Bedrock');
```

```blade
<x-ai-content-marking::notice :marking="$description->marking" />
<p>{{ $description->html() }}</p>
```

The notice renders "Created using generative AI" in the application's locale, and `html()` writes
the escaped text inside schema.org microdata that names the IPTC Digital Source Type term
`trainedAlgorithmicMedia`. In JSON, a `MarkedText` is the text beside the values of its marking,
and wherever a plain string is expected it is the plain text. `MarkedText::edited()` marks a text a
model rewrote.

`Pushery\AiContentMarking\MarkingReader` finds the markings a rendered page carries, for your own
tests, and `Marking` is castable, so a JSON column keeps the marking with a record.

An image carries its marking as XMP:

```php
use Pushery\AiContentMarking\Images\ImageMarker;
use Pushery\AiContentMarking\Marking;

$path = storage_path('app/images/table.jpg'); // an image a model made

new ImageMarker()->write($path, Marking::generated('Example Image Model'));

new ImageMarker()->read($path)->marksGenerativeAi(); // true
```

The reader also recognizes the XMP other tools write and an embedded C2PA manifest. Every conversion
the media library derives from a marked original carries the original's marking, and
`Pushery\AiContentMarking\Testing\MarkingPipeline` checks in your own suite that your image
pipeline keeps it: [marking images](https://docs.pushery.com/ai-content-marking-for-laravel/images).
Where an image is a deep fake in the sense of the AI Act, the people who see it need a visible
label too. `<x-ai-content-marking::label :marking="$marking" />` renders the one the European
Commission's Code of Practice describes, the acronym "AI" as its main element and beside it
whether the image was generated or modified. Where the image travels on its own, in a mail or as a
download, `Pushery\AiContentMarking\Images\ImageLabeler` draws the acronym into the image itself:
[labeling images](https://docs.pushery.com/ai-content-marking-for-laravel/labeling-images).

A mail carries its marking in a header field, where a DKIM signature can cover it:

```php
use Illuminate\Mail\Mailables\Headers;
use Pushery\AiContentMarking\Mail\MailMarking;

public function headers(): Headers
{
    return new Headers(text: MailMarking::headers($this->reply->marking));
}
```

`MailMarkingReader` reads the field back from a raw mail and names the DKIM signatures that list it.
Where the sender's own signature leaves the field out, as Amazon SES does, `MailMarkingSigner` signs it
on the raw text of the mail before the mail goes out.
A Word document carries its marking in its custom properties, written and read by `DocumentMarker`,
which refuses a part that unpacks to more than a megabyte or declares a document type, so an
uploaded document cannot take the memory of the request reading it:
[marking documents](https://docs.pushery.com/ai-content-marking-for-laravel/documents).
The model register records whether each model you use watermarks its text, and `GapReporter` holds
every output against the layers of marking the European Commission's Code of Practice asks of text:
[marking mail](https://docs.pushery.com/ai-content-marking-for-laravel/mail) and
[the gap report](https://docs.pushery.com/ai-content-marking-for-laravel/gap-report).

The package writes the marking and renders the notice. Whether that meets an obligation of yours
under the AI Act is not decided by it: the
[documentation](https://docs.pushery.com/ai-content-marking-for-laravel/limits) says what it does
and does not do.

## Testing

The test suite is not part of the published package: the tests and their PHPUnit
configuration stay in the development repository, so a clone of this repository has no
`composer test`. [CONTRIBUTING.md](https://github.com/pushery/ai-content-marking-for-laravel/blob/main/CONTRIBUTING.md) says how a change is tested on its way in.

## Security

Please review the [security policy](SECURITY.md) and report vulnerabilities
privately rather than opening a public issue.

## Built by PUSHERY

This package is built and maintained by [PUSHERY](https://www.pushery.com) — a
Berlin-based studio building Laravel applications, SaaS products, and open-source
tools.

Building a Laravel UI? [WireKit](https://www.wirekit.app) is PUSHERY's open-source
Livewire component kit.
Browse the rest of our work at [pushery.com](https://www.pushery.com).

## License

The MIT License (MIT). See [LICENSE](LICENSE) for details.
