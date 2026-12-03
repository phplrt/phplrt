# Automating grammar builds

Goal: a grammar edit without a regenerated parser fails in the pull request, not in production. Two checks, both exit codes:

1. the grammar compiles - `phplrt check`;
2. the committed parser matches the grammar - regenerate, then `git diff --exit-code`.

## Layout

```
resources/grammar/
    grammar.pp3          <- root grammar (%pragma root ...)
    lexemes.pp3          <- %include'd parts
src/Parser/
    LanguageParser.php   <- generated, committed, never edited by hand
```

## Composer scripts (CLI flavour)

```json
{
    "require": {
        "phplrt/runtime": "^4.2"
    },
    "require-dev": {
        "phplrt/compiler": "^4.2"
    },
    "scripts": {
        "grammar:check": "phplrt check resources/grammar/grammar.pp3 -v",
        "grammar:build": "phplrt compile resources/grammar/grammar.pp3 src/Parser/LanguageParser.php --class LanguageParser --namespace \"App\\Parser\" --php 8.1"
    }
}
```

- Composer puts `vendor/bin` on `PATH` for its scripts, so `phplrt` needs no prefix there.
- `\"App\\Parser\"` in JSON becomes `"App\Parser"` for the shell; this works under sh and on Windows. The often-seen `\"App\\\\Parser\"` yields `App\\Parser` on Windows, which the compiler writes verbatim into an unparseable `namespace App\\Parser;`.
- Always pin `--php`; otherwise the output depends on the PHP of whoever ran the script.
- Keep `phplrt/runtime` and `phplrt/compiler` on the same version line: the generated constructor passes the arguments the runtime of that compiler version expects.

## Composer scripts (PHP flavour)

Needed for anything the CLI cannot say: aliased imports, several root grammars merged into one parser, a custom generator, post-processing. One script does both build and staleness check:

```php
<?php
// bin/build-parser.php

declare(strict_types=1);

// Usage: php bin/build-parser.php          regenerate the parser
//        php bin/build-parser.php --check  fail if the committed parser is stale

require __DIR__ . '/../vendor/autoload.php';

use Phplrt\Compiler\Compiler;
use Phplrt\Compiler\Generator\TargetPhpVersion;
use Phplrt\Source\FileSource;

$target = __DIR__ . '/../src/Parser/LanguageParser.php';

$output = (new Compiler())
    ->load(FileSource::createFromPathname(__DIR__ . '/../resources/grammar/grammar.pp3'))
    ->generate()
    ->withNamespaceName('App\Parser')
    ->withClassName('LanguageParser')
    ->withTargetPhpVersion(TargetPhpVersion::Php81);

if (in_array('--check', $argv, true)) {
    if (!is_file($target) || (string) $output !== file_get_contents($target)) {
        fwrite(STDERR, "Parser is out of date, run \"composer grammar:build\"\n");
        exit(1);
    }

    echo "Parser is up to date\n";
    exit(0);
}

$output->save($target);
echo "Generated into $target\n";
```

```json
{
    "scripts": {
        "grammar:build": "php bin/build-parser.php",
        "grammar:stale": "php bin/build-parser.php --check"
    }
}
```

The `--check` form needs no git and no write access, so it also fits a unit test:

```php
public function testParserIsNotStale(): void
{
    $expected = (string) (new Compiler())
        ->load(FileSource::createFromPathname(__DIR__ . '/../resources/grammar/grammar.pp3'))
        ->generate()
        ->withNamespaceName('App\Parser')
        ->withClassName('LanguageParser')
        ->withTargetPhpVersion(TargetPhpVersion::Php81);

    self::assertSame($expected, file_get_contents(__DIR__ . '/../src/Parser/LanguageParser.php'),
        'The grammar has changed, run "composer grammar:build"');
}
```

The generated header contains the compiler version. If the comparison must survive compiler upgrades without a regenerate, strip the `@internal this code has been auto-generated ...` line from both sides before comparing; otherwise regenerate and commit as part of the upgrade.

## GitHub Actions

```yaml
name: Grammar

on:
  push:
    paths: [ 'resources/**', 'src/Parser/**', 'composer.lock' ]
  pull_request:
    paths: [ 'resources/**', 'src/Parser/**', 'composer.lock' ]

jobs:
  grammar:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.4'
      - run: composer install --prefer-dist --no-interaction --no-progress
      - name: Check the grammar
        run: php vendor/bin/phplrt check resources/grammar/grammar.pp3 -v
      - name: Check the parser is not stale
        run: |
          php vendor/bin/phplrt compile resources/grammar/grammar.pp3 src/Parser/LanguageParser.php \
              --class LanguageParser --namespace 'App\Parser' --php 8.1
          git diff --exit-code -- src/Parser/LanguageParser.php
```

`composer.lock` is in `paths` because a compiler upgrade changes the generated header.

## GitLab CI

```yaml
grammar:
  image: php:8.4-cli
  rules:
    - changes: [ 'resources/**/*', 'src/Parser/**/*', 'composer.lock' ]
  before_script:
    - apt-get update -yqq && apt-get install -yqq git unzip
    - curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer
    - composer install --prefer-dist --no-interaction --no-progress
  script:
    - php vendor/bin/phplrt check resources/grammar/grammar.pp3 -v
    - >
      php vendor/bin/phplrt compile resources/grammar/grammar.pp3 src/Parser/LanguageParser.php
      --class LanguageParser --namespace 'App\Parser' --php 8.1
    - git diff --exit-code -- src/Parser/LanguageParser.php
```

`git diff` needs a real checkout; with `GIT_STRATEGY: none` use the PHP `--check` script instead.

## Several grammars

```bash
find resources -name 'grammar.pp3' -print0 | xargs -0 -n1 php vendor/bin/phplrt check
```

`find -exec ... \;` exits 0 even when a check fails; `xargs` propagates the failure. Check root grammars only - an included fragment may not compile on its own.

## Why commit instead of generating on deploy

- Static analysis and IDEs see the real class (constants, reducer methods).
- Production needs only `phplrt/runtime`; the compiler and its dependencies never ship.
- A broken grammar fails in review, and reviewers see the generated diff.
