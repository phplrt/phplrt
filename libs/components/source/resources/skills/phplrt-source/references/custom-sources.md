# Custom sources and drivers

Load this when the built-in sources do not fit: a value type the factory should recognise, data that lives in a database/archive/remote service, or your own `ReadableInterface`.

## Prefer `VirtualSource` over a new class

Data you already hold (a DB row, an archive entry, an HTTP body) needs no new class - name it:

```php
use Phplrt\Source\VirtualSource;

$source = VirtualSource::createFromString("template://{$id}", $body);
```

`new VirtualSource($pathname, $anyReadable)` puts a name on any `ReadableInterface`, including your own implementation. The name is only a label for error headers; it does not have to exist on disk.

## A factory driver

`SourceFactory` holds an ordered list of `Phplrt\Source\Driver\SourceDriverInterface`. `create()` returns a value that already is a `ReadableInterface` as is, then asks each driver in order; the first non-`null` answer wins; if none answers, `NotCreatableException` is thrown.

Driver contract:

- return `null` for a value of a kind it does not recognise;
- return a source for a value it recognises;
- throw a `SourceExceptionInterface` for a value it recognises but cannot convert.

Example: treat strings ending in `.expr` as file paths, keep the defaults for everything else.

```php
use Phplrt\Contracts\Source\ReadableInterface;
use Phplrt\Source\Driver\SourceDriverInterface;
use Phplrt\Source\FileSource;
use Phplrt\Source\SourceFactory;

final class ExprPathnameDriver implements SourceDriverInterface
{
    public function tryCreate(mixed $source): ?ReadableInterface
    {
        if (!\is_string($source) || !\str_ends_with($source, '.expr')) {
            return null;
        }

        return FileSource::createFromPathname($source);
    }
}

$factory = new SourceFactory([
    new ExprPathnameDriver(),                 // first: overrides the string driver for *.expr
    ...SourceFactory::getDefaultDrivers(),
]);

$factory->create('/app/a.expr'); // FileSource
$factory->create('1 + 2');       // StringSource
```

Prepend to override a built-in driver; append to add a fallback. `new SourceFactory()` with no drivers accepts only values that already are sources.

Type-hint `Phplrt\Contracts\Source\SourceFactoryInterface` (package `phplrt/source-factory-contracts`) in code that only needs `create()`.

## Implementing `ReadableInterface`

Worth it only when data arrives in pieces of its own (a paged API) and you do not want to concatenate up front. Rules every implementation must keep:

- `$content` returns the whole data; repeated reads return the same bytes.
- `read(int $offset, int $bytes)`: offsets and counts are bytes from the start; return at most `$bytes`; return everything left when less is available; return `''` at or past the end - never throw for that.
- Any order, any number of times. Data that arrives once must be remembered - position lookup and error snippets re-read from offset 0.
- Throw only `SourceExceptionInterface` for I/O failures.

`$content` is a `@property-read` on the interface (PHP 8.1 compatibility), so provide it as a public property or through `__get()`:

```php
use Phplrt\Contracts\Source\ReadableInterface;

final class PagedSource implements ReadableInterface
{
    public readonly string $content;

    /**
     * @param list<string> $pages
     */
    public function __construct(array $pages)
    {
        $this->content = \implode('', $pages);
    }

    public function read(int $offset, int $bytes): string
    {
        return \substr($this->content, $offset, $bytes);
    }
}
```

A source that must carry a name implements `Phplrt\Contracts\Source\FileInterface` and exposes a non-empty `$pathname` - or simply wrap it: `new VirtualSource('paged://1', new PagedSource($pages))`.

Do not extend `StringSource`, `FileSource`, `ResourceSource` or `VirtualSource`: they are `@final` by contract.

## Contract packages

| Interface                                                  | Package                             |
|------------------------------------------------------------|-------------------------------------|
| `Phplrt\Contracts\Source\ReadableInterface`                | `phplrt/source-contracts`           |
| `Phplrt\Contracts\Source\FileInterface`                    | `phplrt/source-contracts`           |
| `Phplrt\Contracts\Source\Exception\SourceExceptionInterface` | `phplrt/source-contracts`         |
| `Phplrt\Contracts\Source\SourceFactoryInterface`           | `phplrt/source-factory-contracts`   |

A library that only reads sources should require `phplrt/source-contracts`, not `phplrt/source`.
