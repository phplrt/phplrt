---
name: phplrt-source
description: Wraps text for phplrt lexers, parsers and error printers in source objects (phplrt/source) - StringSource, FileSource, VirtualSource, ResourceSource, SourceFactory with drivers, and the ReadableInterface/FileInterface contracts. Use when choosing how to hand input to a phplrt lexer or parser, naming in-memory input so errors show a file name, reading files, streams, php://input or pipes, reading in chunks with read(), writing a custom source driver or ReadableInterface implementation, or handling SourceExceptionInterface failures (file not found, stream not readable, not rewindable).
---

# phplrt sources

Everything phplrt reads - a grammar, an expression typed by a user, a template - goes in as a *source* object, never as a bare string. A source knows how to hand over its bytes (`$content`, `read()`), and a *named* source also knows what to call itself when an error points at it.

```bash
composer require phplrt/source   # already part of phplrt/runtime
```

Sibling skills: `phplrt-position` (offset -> line:column), `phplrt-error-reporting` (printing errors over a source), `phplrt-lexer` / `phplrt-parser` (what consumes sources), `phplrt-compiler` (loads `.pp3` grammars through the same factory).

## When to use

- You call `$parser->parse(...)` or `$lexer->lex(...)` - both take a `ReadableInterface`, a plain string is a `TypeError`.
- Errors print without a file name and you want `--> name.txt:2:1`.
- Input comes from a file, a stream, `php://stdin`/`php://input`, a database row or a test fixture.
- You accept "anything" (string / `SplFileInfo` / resource / source) in your own API.
- You implement `ReadableInterface` or a factory driver yourself.

## Choosing a source

| You have                                   | Use                                                    | Has a name? |
|--------------------------------------------|--------------------------------------------------------|-------------|
| a string, name irrelevant                  | `StringSource::createFromString($code)`                | no          |
| a string that errors should name           | `VirtualSource::createFromString('input.txt', $code)`  | yes         |
| a file on disk                             | `FileSource::createFromPathname($path)`                | yes         |
| an `SplFileInfo`                           | `FileSource::createFromSplFileInfo($info)`             | yes         |
| an open, seekable stream                   | `ResourceSource::createFromResource($stream)`          | no          |
| an open stream that errors should name     | `VirtualSource::createFromResourceStream('req.json', $stream)` | yes |
| a pipe / stdin / socket                    | `ResourceSource::createFromResource($s)->toSeekableSource()` (see Gotchas) | if it has a URI |
| any other `ReadableInterface`, plus a name | `new VirtualSource('name', $source)`                   | yes         |
| "whatever the caller gave me"              | `SourceFactory::createDefault()->create($value)`       | depends     |

Default rule: **user input -> `VirtualSource`, files -> `FileSource`.** A `VirtualSource` over a string costs nothing and turns `1 | 3` into ` --> user-input.txt:2:1` in every error message.

## Core workflow

```php
use Phplrt\Source\FileSource;
use Phplrt\Source\VirtualSource;

// named in-memory input
$ast = $parser->parse(VirtualSource::createFromString('query.txt', $input));

// a file: nothing is opened until the first read
$ast = $parser->parse(FileSource::createFromPathname(__DIR__ . '/config.dsl'));
```

Accepting several kinds of input in your own API:

```php
use Phplrt\Source\SourceFactory;

final class ConfigReader
{
    private readonly SourceFactory $sources;

    public function __construct(private readonly MyParser $parser)
    {
        $this->sources = SourceFactory::createDefault();
    }

    public function read(mixed $input): mixed
    {
        return $this->parser->parse($this->sources->create($input));
    }
}
```

`SourceFactory::createDefault()->create($value)` maps:

| Value                               | Result                         |
|-------------------------------------|--------------------------------|
| `string`                            | `StringSource` (the code itself, **never a pathname**) |
| `\SplFileInfo`                      | `FileSource`                   |
| stream resource                     | `ResourceSource`               |
| anything already `ReadableInterface`| the very same object           |
| anything else                       | `NotCreatableException`        |

`create()` is idempotent, so it is safe on a value that may already be a source. To pass a file *path*, wrap it: `$factory->create(new \SplFileInfo($path))` or use `FileSource` directly.

## Reading

All sources implement `Phplrt\Contracts\Source\ReadableInterface`:

```php
$source->content;          // string, the whole source; repeated reads give the same data
$source->read(0, 4096);    // at most 4096 bytes at byte offset 0
$source->read(999999, 10); // '' - past the end is not an error
```

Offsets and sizes are **bytes**, never characters. `read()` returns fewer bytes near the end and `''` at or past the end; a negative offset or a non-positive byte count throws (`NegativeOffsetException`, `NonPositiveBytesCountException`).

Chunked reading loop:

```php
for ($offset = 0;; $offset += \strlen($chunk)) {
    $chunk = $source->read($offset, 4096);

    if ($chunk === '') {
        break;
    }

    // ...
}
```

Every concrete source (they all extend `Phplrt\Source\Readable`) also has `getContents()` (alias of `$content`) and `__toString()`.

### Class-specific members

```php
$file = FileSource::createFromPathname($path);
$file->pathname;    // non-empty-string, exactly as given
$file->isExists;    // is_file()
$file->isReadable;  // is_readable()
$file->size;        // filesize(), throws when missing
$file->modifiedAt;  // filemtime(), throws when missing

$res = ResourceSource::createFromResource($stream);
$res->uri;          // stream URI or null
$res->mode;         // "rb", "r+", ...
$res->isSeekable;
$res->isLocal;
$res->toSeekableSource(); // StringSource, or VirtualSource named by the URI

$named = VirtualSource::createFromString('a.txt', '...');
$named->pathname;   // 'a.txt' - the only thing it adds over the wrapped source
```

Type-hint `ReadableInterface` to accept any source and `FileInterface` (has `$pathname`; implemented by `FileSource` and `VirtualSource`) where you need the name.

There is no size, hash or identity API on the contract: only `FileSource` knows `size`. Hash `$source->content` yourself if you need a cache key.

## Errors

Everything a source throws implements `Phplrt\Contracts\Source\Exception\SourceExceptionInterface`. Catch that interface, not the concrete classes:

```php
use Phplrt\Contracts\Source\Exception\SourceExceptionInterface;

try {
    $ast = $parser->parse(FileSource::createFromPathname($path));
} catch (SourceExceptionInterface $e) {
    // e.g. File "/no/such/file" not found
}
```

The concrete classes live in `Phplrt\Source\Exception\` and extend the SPL bases: `\InvalidArgumentException` for bad `read()` arguments, `\RuntimeException` for I/O (missing file, unreadable or closed stream, nothing to create a source from), `\LogicException` for serialization of streams that cannot be reopened.

Failures are lazy: `FileSource::createFromPathname('/missing')` succeeds; the exception comes from the first `content` / `read()` / `size`. Check `isExists` first or catch at the read.

## Gotchas

- **A string given to the factory is code, not a path.** `create('/app/x.txt')` parses the literal text `/app/x.txt`. Use `SplFileInfo` or `FileSource`.
- **`StringSource` has no name**, so errors print the snippet without a ` --> file:line:col` header. Use `VirtualSource` whenever a human reads the error.
- **Pipes and stdin cannot be read twice.** A `ResourceSource` over a non-seekable stream caches `$content`, but `read()` always goes back to the stream and throws `StreamNotRewindableException` for any offset before the current position. Error printing and position lookup read from offset 0 with `read()`, so an error over such a source cannot show its snippet. Convert once, up front:

  ```php
  $source = ResourceSource::createFromResource(\STDIN)->toSeekableSource();
  $parser->parse($source); // StringSource, or VirtualSource named "php://stdin"
  ```

  `toSeekableSource()` reads everything into memory and is the last read the stream will see.
- **A stream source starts where the stream was.** If the resource was already `fseek`ed or partly read, offset 0 of the source is that position, not the start of the file.
- **Who closes the stream:** `ResourceSource` never closes a resource it was given (`createFromResource()`, `autoclose: false`). Pass `new ResourceSource($stream, autoclose: true)` to hand ownership over. `FileSource` opens its own handle on the first read, keeps a shared `flock()` on it, and closes it when the source is destroyed - do not keep a `FileSource` alive while you need to rewrite that file.
- **Write-only streams are rejected at construction** (`StreamNotReadableException`), not at the first read.
- **Serializing a `ResourceSource`** reopens it by URI in `rb` mode; streams without a URI or `php://memory`/`php://temp`/stdio throw `StreamNotSerializableException`. Use `toSeekableSource()` before serializing.
- **The concrete classes are `@final` by contract.** Do not extend them; wrap with `VirtualSource` or implement `ReadableInterface`.
- **Old names** (`File`, `Source`, `Stream`, `VirtualFile`, `VirtualStreamingFile`) are deprecated class aliases, and the `Readable::fromSources()` / `fromPathname()` / `new()` / `empty()` / `fromResource()` / `fromSplFileInfo()` statics are deprecated. New code uses the `create*()` named constructors and `SourceFactory`.
- **Contract properties are declared as `@property-read` tags**, not real interface properties (PHP 8.1 support). A hand-written implementation must still provide a readable `$content` (and `$pathname` for `FileInterface`) - a public property or `__get()` both work.

## Extending

Custom drivers for `SourceFactory`, implementing `ReadableInterface` by hand, and the contract rules an implementation must keep: [references/custom-sources.md](references/custom-sources.md).

## Checklist

- [ ] Parser/lexer receive a `ReadableInterface`, not a string.
- [ ] User-facing input is wrapped in `VirtualSource` (or is a `FileSource`) so errors carry a name.
- [ ] File paths go through `FileSource` / `SplFileInfo`, never as a string to the factory.
- [ ] Pipes, stdin, sockets are converted with `toSeekableSource()` before parsing.
- [ ] `SourceExceptionInterface` is caught where files or streams are read.
- [ ] Ownership of every resource is clear (`autoclose: true` or you `fclose()` it).
- [ ] No deprecated aliases or `Readable::from*()` statics in new code.
