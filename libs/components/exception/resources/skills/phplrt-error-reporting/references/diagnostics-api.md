# Analyzer, SnippetReader and custom renderers

Load this when you need error **data** rather than the printed picture: JSON/LSP/CI diagnostics, an HTML highlighter, or your own `RendererInterface`.

## `Analyzer` -> `FailureResult`

```php
use Phplrt\Exception\Analyzer;

$result = (new Analyzer())->analyze($e); // may throw SourceExceptionInterface

$result->class;    // FQCN of the exception ('' allowed)
$result->message;  // getMessage() ('' allowed)
$result->source;   // ReadableInterface
$result->position; // PositionInterface: line/column of the fragment start, bytes, 1-based
$result->level;    // FailureLevel::Error | Warning | Debug
$result->interval; // ?FailureInterval: offset, length, endsAt (bytes)
$result->previous; // ?FailureResult for $e->getPrevious()
```

Where the values come from:

| Exception                                       | `source`                        | `interval`                                   | `position`                     |
|-------------------------------------------------|---------------------------------|----------------------------------------------|--------------------------------|
| parser `RuntimeExceptionInterface`              | `$e->source`                    | `token->offset`, `$e->length ?? token->size` | from the interval offset       |
| lexer `RuntimeExceptionInterface`               | `$e->source`                    | `token->offset`, `token->size`               | from the interval offset       |
| any other `Throwable`                           | `FileSource` over `getFile()`   | `null`                                       | `getLine()`, column 1          |

An exception implementing both contracts is read as a parser one (its `length` can cover a whole rule). The chain is collected iteratively, so deep `previous` chains are fine.

`new Analyzer(positions: $positionFactory)` accepts any `PositionFactoryInterface` (e.g. `new PositionFactory(chunkSize: 8192)`).

### To JSON / LSP

```php
use Phplrt\Contracts\Source\FileInterface;
use Phplrt\Exception\Analyzer;

$diagnostics = [];

for ($current = (new Analyzer())->analyze($e); $current !== null; $current = $current->previous) {
    $diagnostics[] = [
        'file'     => $current->source instanceof FileInterface ? $current->source->pathname : null,
        'line'     => $current->position->line,
        'column'   => $current->position->column, // BYTES; convert for LSP (UTF-16)
        'offset'   => $current->interval?->offset,
        'length'   => $current->interval?->length,
        'severity' => $current->level->value,     // "error" | "warning" | "debug"
        'code'     => $current->class,
        'message'  => $current->message,
    ];
}

echo \json_encode($diagnostics, \JSON_UNESCAPED_SLASHES);
```

Filter out entries whose `source` is a PHP file if the chain contains internal exceptions.

### Overriding values

`FailureResult` is immutable; `with(...)` takes named arguments and returns a copy:

```php
use Phplrt\Exception\Analysis\FailureInterval;
use Phplrt\Position\PositionFactory;

$moved = $result->with(source: $source, interval: new FailureInterval(offset: 16, length: 7));

// with() does not recompute the position - do it yourself if you read it
$moved = $moved->with(position: (new PositionFactory())->createFromOffset($moved->source, 16));
```

A `FailureResult` can also be built by hand for any fragment of any source, no exception needed:

```php
use Phplrt\Exception\Analysis\FailureInterval;
use Phplrt\Exception\Analysis\FailureResult;
use Phplrt\Position\Position;

$fragment = new FailureResult(
    class: '',
    message: '',
    source: $source,
    position: new Position(),                          // ignored when interval is set
    interval: new FailureInterval(offset: 26, length: 4),
);
```

## `SnippetReader` -> lines

```php
use Phplrt\Exception\Snippet\CapturedSourceLine;
use Phplrt\Exception\SnippetReader;

foreach ((new SnippetReader())->read($fragment, lines: 1) as $number => $line) {
    $mark = $line instanceof CapturedSourceLine
        ? \substr($line->value, $line->captured->offset, $line->captured->length)
        : '';

    \printf("%d @%d %-16s %s\n", $number, $line->offset, $line->value, $mark);
}
// 1 @0 name = "phplrt"
// 2 @16 version = four   four
// 3 @31 debug = true
```

- `read(FailureResult $info, int $lines = SnippetReader::DEFAULT_LINES_AROUND)` - context lines before and after (default 2; `0` = only the fragment's lines). Lines that do not exist are simply absent. The array is keyed by line number.
- `SourceLine`: `number` (1-based), `offset` (byte where the line starts), `value` (without `\n`; the `\r` of CRLF is stripped too).
- `CapturedSourceLine` adds `captured` - a `FailureInterval` in **bytes from the start of the line**, ready for `substr($line->value, ...)`. A multi-line fragment captures every line it touches; whole middle lines get `[0..strlen]`.
- No interval: column 1 -> the whole line is captured; any other column -> a zero-length capture at that byte.
- `new SnippetReader(positions: $factory, chunkSize: SnippetReader::DEFAULT_CHUNK_SIZE)` - memory per read is one chunk, whatever the source size.

## A custom renderer

`Phplrt\Exception\Printer\Renderer\RendererInterface::render(FailureResult $error, \Throwable $e): string`. Example: one line per error for CI logs.

```php
use Phplrt\Contracts\Source\FileInterface;
use Phplrt\Exception\Analysis\FailureResult;
use Phplrt\Exception\ErrorPrinter;
use Phplrt\Exception\Printer\Renderer\RendererInterface;
use Phplrt\Exception\Snippet\CapturedSourceLine;
use Phplrt\Exception\SnippetReader;

final class CompactRenderer implements RendererInterface
{
    public function __construct(
        private readonly SnippetReader $reader = new SnippetReader(),
    ) {}

    public function render(FailureResult $error, \Throwable $e): string
    {
        foreach ($this->reader->read($error, lines: 0) as $line) {
            if ($line instanceof CapturedSourceLine) {
                return \sprintf(
                    '%s:%d:%d: %s: %s',
                    $error->source instanceof FileInterface ? $error->source->pathname : '-',
                    $line->number,
                    $line->captured->offset + 1, // byte column
                    $error->level->value,
                    $error->message,
                );
            }
        }

        return $error->message;
    }
}

echo (new ErrorPrinter(new CompactRenderer()))->print($e);
// expr.txt:2:1: error: Syntax error, unexpected "+" (T_P), T_N expected
```

The renderer receives only the outermost `FailureResult`; walk `$error->previous` yourself if you want the chain. The built-in Rust-style renderers are `RawRustStyleRenderer` / `AnsiRustStyleRenderer` (both extend the abstract `RustStyleRenderer` and accept a `SnippetReader` in the constructor); extend `RustStyleRenderer` only to change colors/frame - for a different layout implement `RendererInterface`.
