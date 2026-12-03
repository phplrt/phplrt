---
name: phplrt-error-reporting
description: Turns phplrt lexer/parser exceptions and your own semantic errors into readable Rust-style diagnostics with a source snippet and caret underline (phplrt/exception) - ErrorPrinter, PrintableError overrides, RawRustStyleRenderer/AnsiRustStyleRenderer, custom RendererInterface, Analyzer with FailureResult/FailureInterval/FailureLevel, SnippetReader with SourceLine/CapturedSourceLine. Use when catching parse errors, showing syntax errors to users, pointing type-checker or validator errors at an AST node offset, disabling colors, producing JSON/LSP/CI diagnostics, or checking how @error grammar messages surface.
---

# phplrt error reporting

`phplrt/exception` renders any `Throwable` as a compiler-style diagnostic:

```
error[UnexpectedTokenException]: Syntax error, unexpected "+" (T_PLUS), T_NUMBER expected
 --> expr.txt:2:3
1 | 1 + 2
2 | + +
  |   ^
#0 .../Parser.php(257): ...
```

It is a **suggested**, not required, dependency of the lexer and parser. With it installed, `(string) $e` on any phplrt lexer/parser/compiler runtime exception prints the snippet; without it, the plain PHP exception string is printed.

```bash
composer require phplrt/exception   # ask the user first; runtime dep if you print errors in production
```

Sibling skills: `phplrt-source` (naming sources), `phplrt-position` (offset <-> line:column), `pp3-grammar` (writing `@error(...)` messages), `phplrt-parser` / `phplrt-lexer` (the exceptions themselves).

## Three layers

| Class            | Gives you                                    | Use when                               |
|------------------|----------------------------------------------|----------------------------------------|
| `ErrorPrinter`   | a `PrintableError` -> string                 | showing an error to a human            |
| `Analyzer`       | a `FailureResult` (plain data, chain)        | JSON, LSP, CI annotations, your own UI |
| `SnippetReader`  | the source lines around a fragment           | your own renderer / HTML highlighting  |

`ErrorPrinter` = `Analyzer` + a renderer that uses `SnippetReader`. Details of the lower two: [references/diagnostics-api.md](references/diagnostics-api.md).

## Core workflow: catch and print a parse error

1. **Name the input** - a `StringSource` has no name, so there is no ` --> file:line:col` line. Use `VirtualSource` or `FileSource` (see `phplrt-source`).
2. **Catch by contract**, not by concrete class.
3. **Print** with `ErrorPrinter`, or read `$e->token` / `$e->source` for your own message.

```php
use Phplrt\Contracts\Lexer\Exception\LexerExceptionInterface;
use Phplrt\Contracts\Parser\Exception\ParserExceptionInterface;
use Phplrt\Contracts\Source\Exception\SourceExceptionInterface;
use Phplrt\Exception\ErrorPrinter;
use Phplrt\Source\VirtualSource;

try {
    $ast = $parser->parse(VirtualSource::createFromString('expr.txt', $input));
} catch (SourceExceptionInterface $e) {
    // the input could not be read at all
} catch (LexerExceptionInterface|ParserExceptionInterface $e) {
    \fwrite(\STDERR, (new ErrorPrinter())->print($e) . "\n");
}
```

Each stage also has a `RuntimeExceptionInterface` (`Phplrt\Contracts\Lexer\Exception\…`, `Phplrt\Contracts\Parser\Exception\…`): "the input is wrong", as opposed to a broken lexer/grammar setup. Both carry the data to build your own message:

```php
$e->getMessage();  // Syntax error, unexpected "+" (T_PLUS), T_NUMBER expected
$e->source;        // the ReadableInterface being parsed
$e->token->name;   // "T_PLUS"
$e->token->value;  // "+"
$e->token->offset; // byte offset, 0-based
$e->token->size;   // bytes
$e->length;        // parser only: fragment size in bytes, or null = token size
```

A character the lexer cannot read usually reaches you through the parser: compiled grammars emit an unknown token and the parser reports `unexpected "@" (unknown token), T_PLUS expected`. Catch both contracts and you do not need to care which stage noticed.

## Grammar `@error` messages

`@error("...")` in a `.pp3` grammar (syntax: `pp3-grammar` skill) replaces the default "Syntax error, unexpected …" **message** of the parser exception. Nothing else changes: same exception class (`UnexpectedTokenException`), same token/offset, same rendering; the exception code becomes the id of the rule the message belongs to (default messages have code `0`). Placeholders such as `{value}`, `{line}`, `{column}`, `{expected}` are already substituted in `getMessage()`.

```
// Sum : <T_NUMBER> (::T_PLUS:: <T_NUMBER> @error("a number is expected after the plus, got {value} at {line}:{column}"))* ;
error[UnexpectedTokenException]: a number is expected after the plus, got + at 1:5
 --> expr.txt:1:5
1 | 1 + +
  |     ^
```

## Your own errors (type checker, validator, evaluator)

Any exception can point at your source. Keep byte offsets on AST nodes (see `phplrt-position`), then override the source and the fragment:

```php
use Phplrt\Exception\ErrorPrinter;
use Phplrt\Source\VirtualSource;

$source = VirtualSource::createFromString('config.txt', "name = \"phplrt\"\nversion = four\ndebug = true");

echo (new ErrorPrinter())
    ->print(new \DomainException('Expected a number'))
    ->withSource($source)
    ->withInterval(offset: 26, length: 4);
```

```
error[DomainException]: Expected a number
 --> config.txt:2:11
1 | name = "phplrt"
2 | version = four
  |           ^^^^
3 | debug = true
#0 {main}
```

Without `withSource()`, a non-phplrt exception is shown in **the PHP file it was thrown from**, at `getLine()` - almost never what a user wants.

Self-printing exception, so `echo $e` and uncaught errors look like phplrt's own:

```php
use Phplrt\Contracts\Source\ReadableInterface;
use Phplrt\Exception\ErrorPrinter;

final class TypeException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly ReadableInterface $source,
        public readonly int $offset,
        public readonly int $length = 0,
    ) {
        parent::__construct($message);
    }

    public function __toString(): string
    {
        try {
            return (string) (new ErrorPrinter())
                ->print($this)
                ->withSource($this->source)
                ->withInterval($this->offset, $this->length);
        } catch (\Throwable) {
            return parent::__toString(); // __toString must never throw
        }
    }
}
```

An exception that implements `Phplrt\Contracts\Parser\Exception\RuntimeExceptionInterface` (or the lexer one) needs no overrides - `print($this)` reads `source`, `token` and `length` from the contract.

## `PrintableError` overrides

`print()` returns an immutable `PrintableError`; every `with*()` returns a copy, and the source is read only when it is cast to string (`render()` / `__toString()`).

```php
use Phplrt\Exception\Analysis\FailureLevel;
use Phplrt\Position\Position;

$printed = $printer->print($e)
    ->withMessage('...')               // text after the "error[...]:"; '' drops ": message"
    ->withClass('E0042')               // name in brackets; '' prints just "error"
    ->withLevel(FailureLevel::Warning) // error | warning | debug
    ->withSource($source)
    ->withInterval(26, 4)              // bytes; length 0 = a single caret
    ->withoutInterval()                // with withPosition(): column 1 underlines the whole line,
    ->withPosition(new Position(3, 5)) //   any other column one caret
    ->withRenderer($renderer);         // per-error renderer

$printed->error;     // the FailureResult behind it
$printed->exception; // the original Throwable
```

`FailureLevel::fromException($e)` maps an `\ErrorException` severity (`E_*WARNING` -> `Warning`, notices/deprecations -> `Debug`, rest -> `Error`); any other exception is `Error`.

## Renderers and colors

```php
use Phplrt\Exception\ErrorPrinter;
use Phplrt\Exception\Printer\Renderer\AnsiRustStyleRenderer;
use Phplrt\Exception\Printer\Renderer\RawRustStyleRenderer;

new ErrorPrinter();                              // RustStyleRenderer::createDefault()
new ErrorPrinter(new RawRustStyleRenderer());    // never colored - logs, tests, HTTP responses
new ErrorPrinter(new AnsiRustStyleRenderer());   // always colored
```

The default picks ANSI only when `STDOUT` is a TTY (and on Windows the console supports VT100); `NO_COLOR` disables and `FORCE_COLOR` forces colors. The decision is about STDOUT even if you write to a file or an HTTP body - **pass `RawRustStyleRenderer` explicitly for anything that is not the terminal**, and in tests.

A one-line-per-error renderer (`RendererInterface::render(FailureResult $error, \Throwable $e): string`) is shown in the reference file.

## Gotchas

- **The stack trace is always appended** by the Rust-style renderers (`$e->getTraceAsString()`, including `#0 {main}`). For end users, write a custom renderer or cut the output at `"\n#0 "`.
- **The whole `getPrevious()` chain is printed**, innermost first, each with its own snippet - previous exceptions thrown from PHP files show PHP source. Wrap with `previous:` only when that is what you want. A wrapper with the same message, source and fragment as its previous replaces it instead of printing twice.
- **A failure whose source cannot be read is silently dropped** from the output (only the rest and the trace remain). This happens for a `ResourceSource` over a pipe/stdin - convert with `toSeekableSource()` before parsing.
- **The header column is in characters** (graphemes via intl/mbstring when available; a tab counts as one), while `PositionFactory` and `FailureResult::$position` use **bytes**. They differ on non-ASCII lines. Tabs are expanded to 4-column stops only in the drawn line.
- **`withSource()` / `withInterval()` do not recompute `$printed->error->position`.** The renderer derives the header from the fragment, so the output is right, but the data keeps the original value (e.g. the PHP line). Recompute with `PositionFactory` if you read it.
- **`withMessage('')` does not hide the header** - it removes `: message`; `error[Class]` stays. Pair with `withClass('')` for a bare `error`.
- Offsets passed to `withInterval()` are bytes; negative values are clamped to `0`.
- `ErrorPrinter::print()` analyses eagerly and may throw `SourceExceptionInterface` (the position is computed); rendering may throw it too. In a `__toString()` always catch `\Throwable`.
- Parser/lexer `__toString()` already falls back to the plain exception string if anything fails, so `echo $e` is safe.

## Checklist

- [ ] Every user-facing input is a named source (`VirtualSource` / `FileSource`).
- [ ] Errors are caught via `LexerExceptionInterface` / `ParserExceptionInterface` / `SourceExceptionInterface`.
- [ ] Semantic errors carry the AST node's byte offset and length and use `withSource()` + `withInterval()`.
- [ ] Non-terminal output uses `RawRustStyleRenderer`; tests never depend on TTY detection.
- [ ] The trailing stack trace is acceptable, or a custom renderer is used.
- [ ] Machine-readable output uses `Analyzer` data, not parsed text.
- [ ] Byte vs character columns are not mixed when sending positions elsewhere.
