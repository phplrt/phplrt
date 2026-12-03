---
name: phplrt-position
description: Converts byte offsets inside a phplrt source into human line:column positions and back (phplrt/position) - Position, PositionFactory, PositionInterface/PositionFactoryInterface. Use when turning token or AST node offsets into "file:line:column" for diagnostics, linters, LSP or IDE integrations, jumping from a line/column back to an offset, or when columns look wrong because of UTF-8, tabs or CRLF line endings.
---

# phplrt positions

Lexers, parsers and reducers work in **byte offsets** from the start of a source. People work in **line:column**. `PositionFactory` converts between the two by reading the source and counting `"\n"`.

```bash
composer require phplrt/position   # a dependency of phplrt/parser already
```

Sibling skills: `phplrt-source` (the sources being measured), `phplrt-error-reporting` (prints positions for you - reach for it first if you only need an error message), `phplrt-parser` / `pp3-grammar` (where `$offset` on AST nodes comes from).

## Core API

```php
use Phplrt\Position\Position;
use Phplrt\Position\PositionFactory;
use Phplrt\Source\StringSource;

$source = StringSource::createFromString("first line\nsecond line\nthird line");
$factory = new PositionFactory();

$position = $factory->createFromOffset($source, 18);
echo $position;          // "2:8"
echo $position->line;    // 2
echo $position->column;  // 8

echo $factory->createOffsetFromPosition($source, new Position(2, 8)); // 18
```

- `createFromOffset(ReadableInterface $source, int $offset): Position`
- `createOffsetFromPosition(ReadableInterface $source, PositionInterface $position): int`
- `new Position(int $line = 1, int $column = 1)` - immutable, `__toString()` gives `"line:column"`.
- `new PositionFactory(int $chunkSize = PositionFactory::DEFAULT_CHUNK_SIZE)` - bytes read per `read()` call (64 KiB).

Both line and column are **one-based** (`PositionInterface::MIN_LINE` / `MIN_COLUMN` are `1`). Offsets are zero-based.

## Clamping, not throwing

Both directions clamp out-of-range input to the nearest valid place, so arithmetic on offsets is safe:

```php
$factory->createFromOffset($source, 999);                          // 3:11  (end of source)
$factory->createFromOffset($source, -5);                           // 1:1
$factory->createOffsetFromPosition($source, new Position(2, 999)); // 22    (end of line 2)
$factory->createOffsetFromPosition($source, new Position(99, 1));  // 33    (end of source)
```

Only `Position` itself refuses bad numbers: `new Position(0)` or a column below 1 throws `Phplrt\Position\Exception\InvalidArgumentException` (it implements `SourceExceptionInterface`, so it is caught with source failures). So does `new PositionFactory(0)`.

## Locating AST nodes

Keep the offset on every node in the reducer (`$offset` in a `.pp3` reducer is the byte offset where the rule starts; `$length`/`$end` also exist - see `pp3-grammar` / `phplrt-parser`), then convert only when you need to show it:

```php
use Phplrt\Compiler\Compiler;
use Phplrt\Position\PositionFactory;
use Phplrt\Source\VirtualSource;

final class NameNode
{
    public function __construct(
        public readonly int $offset,
        public readonly string $name,
    ) {}
}

$parser = (new Compiler())->load(<<<'PP3'
    %token T_NAME [a-z]+
    %skip  T_WS   \s+
    Names : Name()* ;
    Name -> { return new \NameNode($offset, $children->value); } : <T_NAME> ;
    PP3)->getParser(); // dev-loop only; ship a generated parser (see phplrt-compiler)

$source = VirtualSource::createFromString('names.txt', "alpha\n  beta gamma");
$positions = new PositionFactory();

foreach ($parser->parse($source) as $node) {
    $at = $positions->createFromOffset($source, $node->offset);
    \printf("%s at %s:%d:%d\n", $node->name, $source->pathname, $at->line, $at->column);
}
// alpha at names.txt:1:1
// beta at names.txt:2:3
// gamma at names.txt:2:8
```

A token gives the same data: `$token->offset` (start, bytes) and `$token->size` (length, bytes).

Store offsets, not positions: an offset is one `int`, and each conversion re-reads the source from the start up to that offset. Converting many offsets in a large source is O(n) each - if you need thousands, compute the line starts once yourself (`strpos` loop over `$source->content`) and binary-search them.

## Columns are bytes

The column is "bytes since the last `\n`, plus one". It is not a character, grapheme or display column:

| Text before the offset on that line | Column |
|-------------------------------------|--------|
| `ключ ` (4 Cyrillic letters + space, 9 bytes) | `10`, not `6` |
| `\t` (one tab)                      | `2`, not `5` or `9` |
| `a\r` on a CRLF line                | `\r` counts as a byte on the line |

- Line breaks are `"\n"` only. In CRLF text the `\r` belongs to the line: `createOffsetFromPosition($src, new Position(1, 999))` on `"a\r\nb"` returns `2` (the `\r`), not `1`. Old-Mac `"\r"`-only text is one line.
- For an editor/LSP that wants UTF-16 or character columns, take the line's bytes (`substr` from the line start to the offset) and measure them with `mb_strlen()` or count UTF-16 units yourself.
- The `phplrt-error-reporting` renderer prints **character** columns in its ` --> file:line:col` header, so its column can differ from `PositionFactory`'s for non-ASCII lines. Do not compare the two.

## Sources it can read

The factory only uses `$source->read($offset, $bytes)` from offset 0 forward, never `$content`, and never past the requested offset (a position near the start of a huge file costs one chunk). Any `ReadableInterface` works, with one exception: a `ResourceSource` over a pipe or stdin throws `StreamNotRewindableException` once it has been read past the start. Convert such sources with `->toSeekableSource()` first (see `phplrt-source`).

## Bring your own

Type-hint the contracts so callers can swap the implementation:

```php
use Phplrt\Contracts\Position\PositionFactoryInterface;
use Phplrt\Contracts\Source\FileInterface;

function report(PositionFactoryInterface $factory, FileInterface $source, int $offset): string
{
    $position = $factory->createFromOffset($source, $offset);

    return \sprintf('%s:%d:%d', $source->pathname, $position->line, $position->column);
}
```

| Interface                                            | Package                               |
|------------------------------------------------------|---------------------------------------|
| `Phplrt\Contracts\Position\PositionInterface`        | `phplrt/position-contracts`           |
| `Phplrt\Contracts\Position\PositionFactoryInterface` | `phplrt/position-factory-contracts`   |

An implementation must be immutable, one-based, clamp out-of-range input in both directions, and throw only `SourceExceptionInterface`. `$line` / `$column` on `PositionInterface` are `@property-read` tags (PHP 8.1 support) - provide them as public readonly properties.

## Checklist

- [ ] AST nodes / diagnostics store byte offsets; positions are computed on display.
- [ ] Code compares positions with `PositionInterface::MIN_LINE` / `MIN_COLUMN`, not a literal `0`.
- [ ] Columns sent to an editor are converted from bytes to the unit the editor expects.
- [ ] CRLF input is not assumed to have `\r`-free line ends.
- [ ] Pipes/stdin are turned into a seekable source before positions are computed.
