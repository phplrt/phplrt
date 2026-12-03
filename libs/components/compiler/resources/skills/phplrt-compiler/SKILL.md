---
name: phplrt-compiler
description: Turns phplrt grammar files (.pp3, legacy .pp2) into parsers with phplrt/compiler - the Compiler PHP API (load, build, generate, save, getParser, CompilerResult), the `vendor/bin/phplrt` CLI (`check`/`validate`, `compile`, `-v` statistics), code generation options (class, namespace, imports, target PHP version, readonly/abstract/final, custom OutputGeneratorInterface), the "generate once, commit, ship only phplrt/runtime" deployment model, composer scripts and CI staleness checks, and the compiler's error messages. Use when compiling or validating a grammar, generating or regenerating a committed parser class, wiring grammar builds into composer or CI, reading `phplrt check -v` numbers, extending a generated parser, or fixing errors such as UnexpectedTokenException in a grammar, GrammarNotFoundException, UnsupportedPragmaException, DuplicateConstantException, UnsupportedReducerException or "Using $this when not in object context".
---

# phplrt compiler

`phplrt/compiler` reads a grammar file and produces a parser: either in memory (dev loop) or as a generated PHP class you commit. The generated class needs only `phplrt/runtime`; the compiler, its builders, `twig/twig` and `symfony/console` stay in `require-dev`.

```
grammar.pp3 --[ vendor/bin/phplrt compile ]--> src/Parser/MyParser.php --[ phplrt/runtime ]--> your AST
```

Sibling skills: `pp3-grammar` (the grammar language itself), `pp2-grammar` (legacy `.pp2` files and migration), `phplrt-parser` (what the generated class runs on: `parse()`, `analyze()`, `withInitial()`), `phplrt-lexer`, `phplrt-lexer-builder`, `phplrt-parser-builder` (what the compiler drives underneath), `phplrt-source`, `phplrt-error-reporting` (printing the errors below).

## When to use

- A `.pp3`/`.pp2` grammar has to become a parser - for a prototype, a test, or a shipped class.
- You need to validate a grammar in CI, or detect that a committed parser is stale.
- `phplrt check -v` printed numbers you need to interpret (rules collapsing, lookahead, kept).
- A generated parser has to be extended (settings, helpers for reducers, narrowed `parse()` type).
- The compiler threw and you need to find what in the grammar is wrong.

Writing the grammar itself (tokens, rules, reducers, `%pragma`) is `pp3-grammar`.

## The deployment model - decide this first

```bash
composer require phplrt/runtime              # production: lexer + parser + source
composer require --dev phplrt/compiler       # dev only: pulls builders, twig, symfony/console, psr/log
```

Never run `composer require` on the user's behalf without asking.

1. Write `resources/grammar.pp3`.
2. `vendor/bin/phplrt check resources/grammar.pp3 -v` until it is valid **and** the numbers look right.
3. `vendor/bin/phplrt compile ... --class ... --namespace ... --php <lowest supported>` into `src/`.
4. Commit the grammar and the generated file together.
5. CI regenerates and fails on `git diff --exit-code` (staleness check).

Anti-pattern: `(new Compiler())->load(...)->getParser()` in production code. It forces the compiler into `require`, recompiles the grammar on every boot, and fatals with "class not found" where `require-dev` is not installed. `getParser()` is for scripts, tests and the edit-run loop only, or for grammars genuinely supplied at runtime.

## PHP API

All examples run on PHP 8.1+ (hence `(new Compiler())`, not `new Compiler()->...`, which needs 8.4).

```php
use Phplrt\Compiler\Compiler;
use Phplrt\Source\FileSource;
use Phplrt\Source\StringSource;

// Dev loop: a ready \Phplrt\Parser\Parser, built in memory
$parser = (new Compiler())
    ->load(FileSource::createFromPathname(__DIR__ . '/grammar.pp3'))
    ->getParser();

$result = $parser->parse(StringSource::createFromString('2 + 2'));
```

```php
use Phplrt\Compiler\Generator\TargetPhpVersion;

// Generate once, commit the file
(new Compiler())
    ->load(FileSource::createFromPathname(__DIR__ . '/grammar.pp3'))
    ->generate()
    ->withNamespaceName('App\Parser')
    ->withClassName('SumParser')
    ->withTargetPhpVersion(TargetPhpVersion::Php81)
    ->save(__DIR__ . '/src/Parser/SumParser.php');      // creates missing directories
```

```php
$parser = new App\Parser\SumParser();          // runtime: no compiler involved
$parser->parse(StringSource::createFromString('2 + 2'));
```

| Member | What it does |
|---|---|
| `load(mixed $source): self` | Reads a grammar and everything it `%include`s. Call it several times to merge grammars into one lexer + parser. A file reached twice is read once. |
| `build(): CompilerResult` | Compiles what was loaded: `->lexer` (`LexerBuilderResult`), `->parser` (`ParserBuilderResult`). |
| `generate(OutputGeneratorInterface $g = new PhpOutputGenerator()): GeneratedOutput` | Compiles and returns an immutable, `Stringable` output. |
| `getParser(): Parser` | Compiles and returns a runtime `\Phplrt\Parser\Parser` (dev loop). |
| `$compiler->lexer` / `$compiler->parser` | The underlying `LexerBuilder` / `ParserBuilder`, public, for additions the grammar file cannot express. |
| `setLogger(LoggerInterface)` | PSR-3 logger for what the compilation does (the CLI's `-vv` output). |

`GeneratedOutput` (every `with*()` returns a new instance, order does not matter; nothing happens until `save()` or a string cast):

| Method | CLI equivalent | Effect |
|---|---|---|
| `withClassName(?string)` | `-c`, `--class` | Declares a named class. Without it the file `return`s an anonymous parser. Must be a bare class name (no `\`). |
| `withNamespaceName(?string)` | `--namespace` | `namespace ...;` (not validated - see Gotchas). |
| `withClassImport(string $class, ?string $as = null)` | `-u`, `--use` (repeatable, no alias) | `use ...;` lines so reducer code can use short names. |
| `withTargetPhpVersion(TargetPhpVersion)` | `--php 8.1` | Syntax level of the output. Default: the PHP running the generator. |
| `withReadonly(bool = true)` | `--no-readonly` | Drops `readonly` (8.2+) / `@readonly` (8.1). |
| `withClassModifier(ClassModifier::Abstract\|Final\|Default)` | `--abstract`, `--final` | Requires a class name; the two flags are mutually exclusive. |
| `withoutContractsPreloading()` | - | Omits the `\interface_exists(...)` preload lines at the top of the file. |
| `save(string $pathname): self` | the `output` argument | Writes the file, creating directories. |
| `(string) $output` | - | The code without writing it - diff it, reformat it, compare in a test. |

`TargetPhpVersion` cases: `Php81` ... `Php86`, or `TargetPhpVersion::fromString('8.1')`.

What the target changes: 8.1 gets `@readonly` + untyped constants; 8.2 gets `readonly class`; 8.3+ adds typed constants (`public const int T_DIGIT = 1;`) and `new readonly class` for anonymous parsers.

## The CLI

```bash
vendor/bin/phplrt check   resources/grammar.pp3 [-v|-vv]      # alias: validate
vendor/bin/phplrt compile resources/grammar.pp3 src/Parser/SumParser.php \
    --class SumParser --namespace 'App\Parser' --php 8.1 [--use 'App\Ast\Node']... \
    [--no-readonly] [--abstract|--final]
```

- Exit code `0` = valid / written, `1` = any error. The binary finds the autoloader by walking up from its own directory; no config file.
- `check` compiles in memory and writes nothing; it lists the files that **declared rules** (token-only includes are not listed).
- On error the CLI prints only the message (and with `-v` the exception class and trace) - **not the grammar file/line**. For the `--> grammar.pp3:2:1` excerpt, run the load from PHP and `echo $e` (see Errors).
- `php vendor/bin/phplrt help compile` is the authoritative option list.

Full reference with output samples: [references/cli.md](references/cli.md).

### Reading `check -v`

```
 Reducers:  2          rules with a -> { ... } reducer
 Lookahead: 5 / 1      start-prediction table entries / rules that may match empty input
 Kept:      2          rules that must be traced at runtime (less is better)
 Inlined:   1          optional elements / negative predicates read in place (more is better)
 Channels:  2          tokens on a non-default channel (incl. Hidden for %skip, Unknown)
 Subgroups: 0          tokens whose pattern captures groups (less is better)
 PCRE:      100 bytes  size of the single compiled lexer regex
 Rules:   Loaded: 7 / After: 6    rule nodes before / after optimization
 Entrypoints: Name = id           only when the grammar has #kept rules
 Tokens:  Loaded: 3 / After: 4    +1 is the catch-all "Unknown" token - normal
```

The one to watch: **`Rules: After` (and `Reducers`) collapsing to almost nothing** means parsing starts at the wrong rule - typically an `%include` that declares rules sits above your real root, and the first declared rule becomes the root. Everything unreachable is dropped silently. Fix with `%pragma root YourRule`. Compare against the previous build log in CI: a grammar edit that moves these numbers unexpectedly deserves a look.

`-vv` adds a one-line explanation over each number and the compiler's info log (passes run, rules folded, tokens built).

## Errors, briefly

| Message (class) | Stage | Fix |
|---|---|---|
| `Syntax error, unexpected ... expected` (`Phplrt\Parser\Exception\UnexpectedTokenException`) | reading the grammar file | Grammar syntax: a token declaration is one line; `.pp2` habits in a `.pp3` file (`-> state`, `::=`, `-> \Class`). |
| `Rule X refers to the rule named "Y", which has not been defined` / `... is left recursive` (`Phplrt\Parser\Builder\Exception\CompilationFailedException`) | building the parser | Define/rename the rule; rewrite `A : A() x` as `A : x (...)*`. |
| `The /x/ token definition recognizes the same fragment as ... declared before it`, regex errors (`Phplrt\Lexer\Builder\Exception\...`) | building the lexer | Reorder or remove the shadowed token; fix the PCRE. |
| `Unrecognized pragma "..."` (`UnsupportedPragmaException`) | loading | Only the pragmas listed in `pp3-grammar`; `.pp2` only knows `root`. |
| `...: failed to open stream` (`GrammarNotFoundException`) | `%include` | Path is relative to the including file; extension optional. |
| `Grammar files written in the "pp" format are not supported` | loading a `.pp` | Rewrite as `.pp3` (see `pp2-grammar` for the closest syntax). |
| `The parser cannot declare the "X" constant for both the token and the rule named so` (`DuplicateConstantException`) | generating | A `#X` kept rule and a token share a name; rename one. |
| `The rule #N is reduced by ...CallableReducer` (`UnsupportedReducerException`) | generating | A closure was set on `$compiler->parser`; closures cannot be written into code. Put the reducer into the grammar as `-> { ... }`. |
| `An anonymous parser cannot be declared as abstract` | generating | Pass `--class`/`withClassName()`. |
| `Using $this when not in object context` | `getParser()` at runtime | `$this` in a reducer works only in a generated class. |

Class families do **not** share one base: `Phplrt\Compiler\Exception\CompilerException` covers loading/generation, but grammar syntax errors and builder errors come from the parser/builder packages. Catch `\Throwable` around a compile step. Details and how to print any of them with the grammar excerpt: [references/errors.md](references/errors.md).

## Gotchas

- **`load('grammar.pp3')` with a plain string reads the string as grammar text**, not as a path (it goes through `SourceFactory`). Pass `FileSource::createFromPathname(...)` or `new \SplFileInfo(...)`.
- **The format is chosen by extension**: `.pp3` and any unknown extension -> PP3, `.pp2` -> PP2, `.pp` -> error. In-memory sources are PP3.
- **A token declaration ends at the line break.** `'%token T_A a  A : <T_A> ;'` on one line makes everything after the pattern part of the declaration and fails; in-memory grammars need `\n` between declarations.
- **Always pass `--php`/`withTargetPhpVersion()` for committed files.** Without it the output follows the generator's PHP, so a developer on 8.4 and CI on 8.2 produce different files and the staleness check flaps. Pin the lowest version you support.
- **`--php` accepts only `8.1`-`8.6` meaningfully**: `7.x` is rejected, but `8.0`, `8`, or an unknown minor silently produce the newest (8.6) syntax. Double-check the value.
- **The header embeds the compiler version** (`auto-generated by the phplrt compiler vX`). Upgrading `phplrt/compiler` changes the file even with an unchanged grammar - regenerate and commit with the upgrade, and run CI against the locked version.
- **`--namespace` is written verbatim, unvalidated.** In `composer.json` scripts write `--namespace \"App\\Parser\"` (JSON) - it yields `App\Parser` both under sh and on Windows. The four-backslash form `\"App\\\\Parser\"` produces `namespace App\\Parser;` on Windows, a parse error in the generated file.
- **`--class` takes a bare name.** `App\X` is rejected; put the namespace in `--namespace`.
- **`$this` in a reducer** compiles into a non-static method of the generated class (so a subclass can provide helpers), but fails in `getParser()` mode. Helpers a reducer calls must be `protected`/`public` in your subclass.
- **Generated reducers are `private` methods**, so a subclass cannot override them; route behaviour through `$this->helper(...)` calls in the grammar instead.
- **From PHP 8.2 targets the generated class is `readonly`**; a subclass must be `readonly` too, or generate with `--no-readonly`. The constructor takes no arguments - your subclass constructor must call `parent::__construct()`.
- **Builder additions survive generation only if they are code**: extra tokens via `$compiler->lexer->addPattern(...)` are fine; closure reducers or runtime embedded lexer objects throw at `generate()`.
- **Kept (`#Rule`) names become class constants** next to token constants (`SumParser::T_DIGIT`, `SumParser::Number`), usable with `$this->parser->withInitial(self::Number)` in a subclass. Mark only rules you need - marking costs optimizations.
- **The generated file says "do not edit".** Anything hand-written goes into a subclass (`CompiledFooParser` generated + `FooParser extends CompiledFooParser` written by hand) or a separate class.

Generated code anatomy, extending it, and custom output generators: [references/generator.md](references/generator.md). Composer scripts, GitHub Actions/GitLab CI and the PHP-side staleness test: [references/automation.md](references/automation.md).

## Checklist

1. `phplrt/compiler` is in `require-dev`; production code references no `Phplrt\Compiler\*`, `LexerBuilder` or `ParserBuilder`.
2. `vendor/bin/phplrt check <grammar> -v` exits 0 and `Rules: After` / `Reducers` are plausible (no collapse to ~1).
3. The compile command pins `--class`, `--namespace` and `--php`; it lives in a composer script, not in someone's shell history.
4. The generated file is committed; re-running the compile then `git diff --exit-code -- <file>` passes.
5. At least one test instantiates the **generated** class (not `getParser()`) and asserts on a parse result.
6. Hand-written behaviour lives in a subclass or reducer helpers, never in the generated file.
