# Hand-written lexers (`LexerInterface`)

Reach for a hand-written lexer when where a token ends is only known while
reading: indentation levels, a heredoc label, nested comments, brace depth of an
embedded language. Everything else belongs in declared patterns
(`phplrt-lexer-builder`, `pp3-grammar`).

## The contract

```php
namespace Phplrt\Contracts\Lexer;

interface LexerInterface
{
    /** @return iterable<array-key, TokenInterface> */
    public function lex(ReadableInterface $source, int $offset = 0): iterable;
}
```

What phplrt relies on:

1. **Start at `$offset`** (bytes) and report **absolute** offsets - from the start
   of the source, not from `$offset`.
2. **`value`** is the exact fragment read; a synthetic token (INDENT, DEDENT,
   an implicit newline) has `''` and occupies zero bytes.
3. **`size`** is the number of bytes consumed. `Phplrt\Lexer\Token\Token` computes
   it from `value` unless you pass `size:`.
4. **Exactly one end-of-input token, last.** `new EndOfInputToken($offset)` with
   the offset where reading stopped. For a nested lexer this offset is where the
   host lexer resumes; for a top-level lexer the parser needs it to finish.
5. **No state on `$this` during `lex()`.** One instance is reused for every
   source (and may run concurrently). Keep stacks/counters in local variables;
   constructor-injected configuration is fine.
6. **Errors implement `RuntimeExceptionInterface`** (`$source`, `$token`).
   Extending `Phplrt\Lexer\Exception\LexerRuntimeException` (abstract,
   constructor `(ReadableInterface $source, TokenInterface $token, string $message, ...)`)
   gives the source-excerpt rendering for free:

   ```php
   use Phplrt\Lexer\Exception\LexerRuntimeException;

   final class IndentationException extends LexerRuntimeException {}
   ```

   Problems with the lexer itself (bad configuration) are plain
   `LexerExceptionInterface`.
7. **Ids.** Non-negative for your tokens; `-1` is end of input, `-2` is the
   pseudo-token `UnknownToken` used in error reports. What the ids must match
   depends on how the lexer is plugged in (below).

Build tokens with `new Token(int $id, ?string $name, ChannelInterface $channel, string $value, int $offset = 0, array $captures = [], ?int $size = null)`.
A token on `Channel::Hidden` (or any channel in the host's skip list) is dropped
from the stream; put comments on a `UserDefinedChannel` to keep them visible.

## Plugging it in

| | Nested lexer (one region) | Whole lexer (the parser's input) |
|---|---|---|
| Builder | `$builder->addEmbeddedLexer('name', new MyLexer())` + a token `->enter('name')` | `$parserResult->toParser(new MyLexer(...))` |
| `.pp3` | `%lexer name -> { new \App\MyLexer() }` + `-> state(name)` | not expressible; the generated parser builds its own lexer |
| Parser sees | the opening token as a `TokenEmbedding`, your tokens in `children` | your tokens directly |
| Your ids | local - nothing outside reads them; reducers switch on `name` | **must equal the ids the grammar was built against** |
| Survives code generation | yes (the expression is written into the generated class) | no - you wire it by hand |

Prefer the nested form. Use the whole-lexer form for things that change the
structure of the entire stream, such as off-side-rule indentation.

## Example: a heredoc body as a nested lexer

The closing label is only known after reading the opening one, so no declared
pattern can stop at it.

```php
use Phplrt\Contracts\Lexer\Channel;
use Phplrt\Contracts\Lexer\LexerInterface;
use Phplrt\Contracts\Source\ReadableInterface;
use Phplrt\Lexer\Builder\LexerBuilder;
use Phplrt\Lexer\Token\EndOfInputToken;
use Phplrt\Lexer\Token\Token;
use Phplrt\Lexer\Token\TokenEmbedding;
use Phplrt\Source\StringSource;

/**
 * Reads "LABEL\n ... \nLABEL" right after a "<<<" opener: a closing
 * delimiter known only at match time, which no declared pattern can express.
 */
final class HeredocLexer implements LexerInterface
{
    public function lex(ReadableInterface $source, int $offset = 0): iterable
    {
        $content = $source->content;
        $tokens = [];

        if (\preg_match('/\G(\w++)\n/', $content, $m, 0, $offset) !== 1) {
            // Nothing to read: give the control back where we started.
            return [new EndOfInputToken($offset)];
        }
        $tokens[] = new Token(0, 'T_LABEL', Channel::Default, $m[0], $offset);
        $offset += \strlen($m[0]);

        $closing = '/^' . \preg_quote($m[1], '/') . '\b/m';
        $end = \preg_match($closing, $content, $c, \PREG_OFFSET_CAPTURE, $offset) === 1
            ? $c[0][1]
            : \strlen($content);   // unterminated: read to the end

        if ($end > $offset) {
            $tokens[] = new Token(1, 'T_BODY', Channel::Default, \substr($content, $offset, $end - $offset), $offset);
        }
        if (isset($c[0])) {
            $tokens[] = new Token(2, 'T_END', Channel::Default, $c[0][0], $end);
            $end += \strlen($c[0][0]);
        }

        // Exactly one terminal token, at the offset this lexer stopped at:
        // the host lexer resumes right there.
        $tokens[] = new EndOfInputToken($end);

        return $tokens;
    }
}

$builder = new LexerBuilder();
$builder->addValue('<<<', 'T_HEREDOC')->enter('heredoc');
$builder->addPattern('[a-z]++', 'T_NAME');
$builder->addPattern('\s++')->hide();
$builder->addEmbeddedLexer('heredoc', new HeredocLexer());
$lexer = $builder->build()->toLexer();

$source = StringSource::createFromString("a <<<EOT\nline 1\nline 2\nEOT b");

foreach ($lexer->lex($source) as $token) {
    echo $token, ' @', $token->offset, ' size=', $token->size, "\n";

    if ($token instanceof TokenEmbedding) {
        foreach ($token->children as $child) {
            echo '    ', $child, "\n";
        }
    }
}
```

```
"a" (T_NAME) @0 size=1
"<<<" (T_HEREDOC) @2 size=24
    "EOT\n" (T_LABEL)
    "line 1\nline 2\n" (T_BODY)
    "EOT" (T_END)
"b" (T_NAME) @27 size=1
end of input @28 size=0
```

The same embedding in a grammar, which is what you ship (the generated parser
instantiates the class, so it only needs the runtime):

```pp3
%token T_HEREDOC  <<<       -> state(heredoc)
%token T_NAME     [a-z]++
%skip  T_WS       \s++
%lexer heredoc -> { new \App\Lexer\HeredocLexer() }
```

The `%lexer` body is a PHP expression (no `return`, no `;`) that must evaluate
to a `LexerInterface`; see `pp3-grammar`.

## Example: INDENT/DEDENT around a built lexer, feeding a parser

A decorator: the declared lexer reads names and line breaks, the wrapper turns
line breaks into `T_NEWLINE`/`T_INDENT`/`T_DEDENT` the way Python does. The
synthetic tokens must have ids the grammar knows, so they are declared in the
builder with patterns that never match, and the ids are taken from the built
result.

```php
use Phplrt\Contracts\Lexer\Channel;
use Phplrt\Contracts\Lexer\LexerInterface;
use Phplrt\Contracts\Lexer\TokenInterface;
use Phplrt\Contracts\Source\ReadableInterface;
use Phplrt\Lexer\Builder\LexerBuilder;
use Phplrt\Lexer\Exception\LexerRuntimeException;
use Phplrt\Lexer\Token\Token;
use Phplrt\Parser\Builder\ParserBuilder;
use Phplrt\Parser\Exception\LexicalErrorException;
use Phplrt\Source\StringSource;

final class IndentationException extends LexerRuntimeException {}

/**
 * Turns the line breaks of the wrapped lexer into Python-style
 * T_NEWLINE / T_INDENT / T_DEDENT tokens.
 */
final class IndentationLexer implements LexerInterface
{
    /**
     * @param array<non-empty-string, int> $ids token name => token id
     */
    public function __construct(
        private readonly LexerInterface $inner,
        private readonly array $ids,
    ) {}

    public function lex(ReadableInterface $source, int $offset = 0): iterable
    {
        $result = [];
        $stack = [0];          // local state: the lexer object stays immutable
        $hasLine = false;      // the current line has content to close

        foreach ($this->inner->lex($source, $offset) as $token) {
            if ($token->channel === Channel::EndOfInput) {
                if ($hasLine) {
                    $result[] = $this->create('T_NEWLINE', '', $token->offset);
                }
                for ($i = \count($stack); $i > 1; --$i) {
                    $result[] = $this->create('T_DEDENT', '', $token->offset);
                }
                $result[] = $token;   // keep the original end of input
                break;
            }

            if ($token->name !== 'T_BREAK') {
                $hasLine = true;
                $result[] = $token;
                continue;
            }

            // T_BREAK is one or more "\n" plus the indentation of the next line
            if (!$hasLine) {
                continue;             // leading blank lines close nothing
            }
            $result[] = $this->create('T_NEWLINE', $token->value, $token->offset);
            $hasLine = false;

            $width = \strlen($token->value) - (int) \strrpos($token->value, "\n") - 1;
            $at = $token->offset + $token->size;

            if ($width > \end($stack)) {
                $stack[] = $width;
                $result[] = $this->create('T_INDENT', '', $at);
                continue;
            }
            while ($width < \end($stack)) {
                \array_pop($stack);
                $result[] = $this->create('T_DEDENT', '', $at);
            }
            if ($width !== \end($stack)) {
                throw new IndentationException($source, $token, 'Unindent does not match any outer level');
            }
        }

        return $result;
    }

    private function create(string $name, string $value, int $offset): TokenInterface
    {
        return new Token($this->ids[$name], $name, Channel::Default, $value, $offset);
    }
}

final class Node
{
    /** @param list<Node> $children */
    public function __construct(public string $name, public array $children) {}
}

$lexer = new LexerBuilder();
$lexer->addPattern('[a-z]++', 'T_NAME');
$lexer->addPattern('(?:\n\h*+)++', 'T_BREAK');   // blank lines included
$lexer->addPattern('\h++')->hide();
// Declared only so that the grammar can refer to them: IndentationLexer
// produces them, the pattern never matches (each one differs, otherwise
// the duplicate check rejects them).
$lexer->addPattern('(*FAIL)n', 'T_NEWLINE');
$lexer->addPattern('(*FAIL)i', 'T_INDENT');
$lexer->addPattern('(*FAIL)d', 'T_DEDENT');
$lexerResult = $lexer->build();

$runtime = new IndentationLexer($lexerResult->toLexer(), \array_flip($lexerResult->names));

$p = new ParserBuilder();
$item = $p->addConcatenation([], 'Item');
$item->setRules([
    $p->addTokenReference('T_NAME'),
    $p->addTokenReference('T_NEWLINE'),
    $p->addOptional($p->addConcatenation([
        $p->addTokenReference('T_INDENT'),
        $p->addRepetition($p->addRuleReference('Item'), min: 1),
        $p->addTokenReference('T_DEDENT'),
    ])),
]);
$item->setReducer(static fn($ctx, array $kids): Node => new Node(
    $kids[0]->value,
    \array_values(\array_filter($kids, static fn($kid): bool => $kid instanceof Node)),
));
$p->setInitialRule($p->addRepetition($item, min: 1));

$parser = $p->build($lexerResult)->toParser($runtime);

echo \json_encode($parser->parse(StringSource::createFromString("a\n  b\n  c\n\n    d\ne"))), "\n";
// [{"name":"a","children":[{"name":"b","children":[]},{"name":"c","children":[{"name":"d","children":[]}]}]},{"name":"e","children":[]}]

try {
    $parser->parse(StringSource::createFromString("a\n    b\n  c"));
} catch (LexicalErrorException $e) {
    // The parser wraps the lexer error; the original is the previous one.
    echo \get_class($e->getPrevious()), ': ', $e->getMessage(), "\n";
    // IndentationException: Unindent does not match any outer level
}
```

Token stream for `"a\n  b\n  c\n\n    d\ne"`:

```
"a" (T_NAME) @0
"\n " (T_NEWLINE) @1      <- the printer collapses "\n  " to "\n "
"" (T_INDENT) @4
"b" (T_NAME) @4
"\n " (T_NEWLINE) @5
"c" (T_NAME) @8
"\n\n " (T_NEWLINE) @9
"" (T_INDENT) @15
"d" (T_NAME) @15
"\n" (T_NEWLINE) @16
"" (T_DEDENT) @17
"" (T_DEDENT) @17
"e" (T_NAME) @17
"" (T_NEWLINE) @18
end of input @18
```

Notes on this pattern:

- The reducer returns objects, not arrays: a sequence's array result is
  flattened into its parent (see `phplrt-parser`).
- `array_flip($lexerResult->names)` is the name-to-id map; `findTokenId($definition)`
  gives one id from a `TokenDefinition`.
- The parser builder refuses references to hidden tokens, so the synthetic tokens
  must be on `Channel::Default` (or a custom channel the grammar names).
- Errors thrown by any lexer during `parse()` reach you as
  `Phplrt\Parser\Exception\LexicalErrorException`, with the lexer exception as
  `getPrevious()` and the same `$source`/`$token`.

## Wrapping vs. reading by hand

- **Wrap** a built lexer when the regular tokens are regular and only the
  stream needs post-processing (indentation, implicit semicolons, joining
  adjacent tokens). You keep the speed of the single compiled regex.
- **Read by hand** (`$source->content`, `preg_match` with `\G` at an offset,
  `strpos`) for a region whose end must be computed: heredocs, nested comments,
  brace-balanced code. phplrt's own grammar compiler reads PHP reducer blocks this
  way, counting braces over `token_get_all()` output.
- Read `$source->content` once into a local: on a `FileSource` every access goes
  through a getter that may hit the file system and may throw a source exception.
