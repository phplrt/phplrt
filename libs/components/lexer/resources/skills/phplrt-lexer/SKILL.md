---
name: phplrt-lexer
description: Runs and extends the phplrt runtime lexer (packages phplrt/lexer and phplrt/lexer-contracts) - calling Lexer::lex() on a source, reading the token stream (Token, EndOfInputToken, byte offsets and sizes, regex captures), nested-lexer tokens (TokenEmbedding and its children), channels (Channel::Default/Hidden/Unknown/EndOfInput, UserDefinedChannel, skip lists), unrecognized input and lexer exceptions (UnrecognizedTokenException, EmptyTokenException, PcreErrorException), printing tokens for debugging, and writing a hand-written LexerInterface (indentation-sensitive blocks, heredocs, a foreign language) that feeds a phplrt parser. Use when tokenizing text with phplrt, inspecting or debugging a token stream, handling unknown tokens or lexer errors, or implementing a custom lexer. Declaring tokens is covered by phplrt-lexer-builder (PHP) and pp3-grammar (.pp3 files).
---

# phplrt runtime lexer

The lexer turns a source into a flat list of tokens. In phplrt the runtime lexer is
`Phplrt\Lexer\Lexer`: one compiled PCRE pattern plus a few lookup tables. It knows
nothing about how those tables were written - a `.pp3` grammar (see `pp3-grammar`),
a `LexerBuilder` (see `phplrt-lexer-builder`), or a generated parser class that
inlines them. This skill is about **running** a lexer, **reading** what it
produces and **writing your own** `LexerInterface`.

Packages:

- `phplrt/lexer-contracts` - `LexerInterface`, `TokenInterface`, `ChannelInterface`,
  `Channel`, `UserDefinedChannel`, the two exception interfaces. Depend on this
  when your code only consumes tokens.
- `phplrt/lexer` - the implementation: `Lexer`, `Token`, `EndOfInputToken`,
  `UnknownToken`, `TokenEmbedding`, `PrettyTokenPrinter`, exceptions. It is part
  of `phplrt/runtime`, so it is a production dependency.

## When to use this skill

- Tokenizing a string/file with an existing phplrt lexer and walking the tokens.
- A parser error says `unexpected "..." (unknown token)` and you need to see what
  the lexer actually produced.
- Reading what a nested lexer (`->enter()` / `state(...)`) put inside a token.
- Separating comments or doc-blocks onto a channel, or asking for hidden tokens back.
- Writing a lexer by hand: indentation (INDENT/DEDENT), heredocs, nested comments,
  an embedded language - anything one regex per token cannot express.

## Core workflow

```php
use Phplrt\Contracts\Lexer\Channel;
use Phplrt\Lexer\Builder\LexerBuilder;
use Phplrt\Source\StringSource;

// Any LexerInterface works; this one comes from phplrt/lexer-builder (dev-time).
$builder = new LexerBuilder();
$builder->addPattern('\d++', 'T_DIGIT');
$builder->addValue('+', 'T_PLUS');
$builder->addPattern('\s++')->hide();
$lexer = $builder->build()->toLexer();

foreach ($lexer->lex(StringSource::createFromString('23 + 42')) as $token) {
    echo $token, "\n";                // "23" (T_DIGIT) ... end of input
    // $token->id      int    position of the definition, -1 for end of input
    // $token->name    ?string 'T_DIGIT', null for anonymous/unknown tokens
    // $token->value   string exact matched bytes
    // $token->offset  int    byte offset from the start of the source
    // $token->size    int    bytes consumed (see TokenEmbedding)
    // $token->channel ChannelInterface, Channel::Default here
}
```

Output:

```
"23" (T_DIGIT)
"+" (T_PLUS)
"42" (T_DIGIT)
end of input
```

`lex(ReadableInterface $source, int $offset = 0): iterable` - the source comes from
`phplrt/source` (`StringSource::createFromString()`, `FileSource`; see
`phplrt-source`). `$offset` is a byte offset to start at; token offsets stay
absolute to the whole source. A negative offset throws `\InvalidArgumentException`.

## The token stream

- **Always terminated.** The last token is an `EndOfInputToken`: id `-1`,
  name `'EndOfInput'`, channel `Channel::EndOfInput`, empty value, offset = where
  reading stopped. Exactly one per stream. The parser relies on it.
- **Byte offsets, not characters.** `offset` and `size` count bytes. Convert to
  line/column with `phplrt-position`, never with `mb_*` on your own.
- **`size` is not always `strlen($value)`.** It is the number of bytes the token
  consumed. They differ only for a `TokenEmbedding`, whose `value` is just the
  opening text while `size` spans everything the nested lexer read.
  `offset + size` of every reported token is where the next one starts
  (once hidden tokens are counted).
- **`id` is the position of the definition** inside *its own* lexer (0, 1, 2 ...).
  Ids are not globally unique: tokens read by a nested lexer have ids from that
  lexer and may equal the outer ids. Tell tokens apart by `name` (or `id` within
  one lexer only).
- **Captures.** `Phplrt\Lexer\Token\Token::$captures` holds the capture groups of
  the matching pattern, in order, `''` for a group that did not participate:
  pattern `%token\h++(?:(\w++):)?(\w++)` on `%token T_B` gives `['', 'T_B']`.
  `captures` is an extra of the implementation, not part of `TokenInterface`.
- **Immutable by contract.** Properties are public for speed; never assign to
  them. Create a new `Token` instead.
- `Phplrt\Lexer\Lexer::lex()` builds the whole list eagerly (an array) and throws
  from the `lex()` call itself. Code accepting any `LexerInterface` must treat the
  result as a plain `iterable` - another implementation may return a generator
  and throw while you iterate.

## Channels

Every token carries a `ChannelInterface`. The built-in ones are cases of the
`Phplrt\Contracts\Lexer\Channel` enum:

| Channel      | What it is                                                    |
|--------------|---------------------------------------------------------------|
| `Default`    | a significant token - what grammar rules are written against  |
| `Hidden`     | read but not reported by default (whitespace, comments)       |
| `Unknown`    | a fragment no definition recognized                           |
| `EndOfInput` | the terminal token                                            |

Anything else is a `UserDefinedChannel` with a `name` (`setChannel('comments')`
in the builder, `-> channel(comments)` in `.pp3`). Compare built-in channels by
identity (`$token->channel === Channel::Hidden`), custom ones by
`$token->channel->name`.

**What is reported is a property of the lexer, not of the token.** `Lexer` takes a
`skip` list of channels (default `Lexer::DEFAULT_SKIP_CHANNELS` = `[Channel::Hidden]`);
tokens on those channels are matched and stepped over without even being built.
Channels are matched **by name**, so a fresh `new UserDefinedChannel('comments')`
skips the tokens of that channel:

```php
use Phplrt\Contracts\Lexer\Channel;
use Phplrt\Contracts\Lexer\UserDefinedChannel;
use Phplrt\Lexer\Builder\Transformer\RuntimeLexerTransformer;

$result = $builder->build();

$everything = (new RuntimeLexerTransformer(skip: []))->transform($result);
$codeOnly = (new RuntimeLexerTransformer(skip: [
    Channel::Hidden,
    new UserDefinedChannel('comments'),
]))->transform($result);
```

The same skip list applies to every nested lexer, and the host lexer also filters
the tokens a hand-written nested lexer returns, so a skipped channel disappears
from `TokenEmbedding::$children` too.

A parser built by phplrt steps over tokens on a user-defined channel unless a rule
names them; tokens on `Unknown` are syntax errors (see `phplrt-parser`).

## Unrecognized input

Two different things happen, and it matters which one you are looking at:

1. **Builder/`.pp3` lexers append a catch-all definition `[^\s]++` on the `Unknown`
   channel** as the last alternative of every lexer and nested lexer. Text no
   definition matches becomes an ordinary `Token` with `name === null`,
   `channel === Channel::Unknown` and the next free id (not `-2`). It is greedy up
   to the next whitespace: with only `\d++` declared, `1 @34 5` yields
   `"@34" (unknown token)`, not `"@"` + `"34"`. Lexing continues; the parser
   reports it (`Syntax error, unexpected "@34" (unknown token), T_DIGIT expected`).
   Detect it by channel, never by id.
2. **Nothing matches at all** (typically whitespace when no whitespace token was
   declared, or a hand-made pattern without a catch-all): `lex()` throws
   `Phplrt\Lexer\Exception\UnrecognizedTokenException`. Its `$token` is an
   `UnknownToken` (id `-2`, up to 64 bytes of the remaining input) and `$source`
   is the source. A lexer never silently truncates: a successful `lex()` covers
   the source in full.

Inside a nested lexer the catch-all can swallow the closing delimiter
(`<A>` with only `a` and `>` declared in the state yields `"A>" (unknown token)`
and the state never exits) - declare the delimiter in a form the catch-all
cannot outrun, or a pattern for the content.

## Exceptions

All implement `Phplrt\Contracts\Lexer\Exception\LexerExceptionInterface`; the ones
raised while reading also implement `RuntimeExceptionInterface` and expose
`$source` and `$token`.

| Exception (`Phplrt\Lexer\Exception\`) | When |
|---|---|
| `UnrecognizedTokenException` | nothing matches at an offset |
| `EmptyTokenException` | a definition matched an empty string (e.g. `\d*`) - a grammar bug, it would loop forever |
| `PcreErrorException` | PCRE gave up (backtrack/recursion limit, invalid UTF-8 with the `u` modifier) |
| `LexerSourceException` | the source itself could not be read (not a runtime exception) |

Runtime exceptions render a source excerpt when cast to string:

```
error[UnrecognizedTokenException]: Unrecognized " second" (unknown token)
1 | first second
  |      ^^^^^^^
```

Catch the contract interfaces, not the concrete classes. Turning them into
user-facing diagnostics is `phplrt-error-reporting`.

## Nested lexers: `TokenEmbedding`

A token that hands reading over to another lexer (`->enter('name')` in the builder,
`-> state(name)` in `.pp3`, or an embedded hand-written lexer) arrives as
`Phplrt\Lexer\Token\TokenEmbedding`: a normal token plus `public array $children`.

```php
foreach ($lexer->lex($source) as $token) {
    if ($token instanceof TokenEmbedding) {
        $token->value;      // '"' - only the opening text
        $token->size;       // bytes up to where the nested lexer stopped
        count($token);      // number of children
        $token[0];          // first child (\OutOfRangeException if absent)
        foreach ($token as $child) { /* $child->name, $child->value */ }
    }
}
```

The children are what the nested lexer reported (its closing token included, its
own end-of-input token excluded), with its own ids; nested embeddings nest
recursively. The outer stream (and the parser) only sees the opening token - a
grammar refers to the opener and a reducer walks `children`. Details and
recipes: [references/embedding.md](references/embedding.md).

## Debugging: printing tokens

`(string) $token` uses `Phplrt\Lexer\Token\Printer\PrettyTokenPrinter`:

| Token | Printed |
|---|---|
| named | `"23" (T_DIGIT)` |
| anonymous | `" "` |
| unknown | `"@34" (unknown token)` |
| custom channel | `"// hi" (T_COMMENT of comments)` |
| end of input | `end of input` |

The printer is lossy on purpose: runs of horizontal whitespace collapse to one
space, `\n`/`\t`/`\0`/`\v` are shown escaped, and values longer than 30 characters
are cut (`"aaaa…" (23+)`). Use `new PrettyTokenPrinter(length: 80)` for longer
values and `var_export($token->value)` when exact bytes matter.

A quick tree dump that also shows hidden tokens:

```php
$dump = static function (iterable $tokens, string $indent = '') use (&$dump): void {
    foreach ($tokens as $token) {
        echo $indent, $token, ' @', $token->offset, "\n";
        if ($token instanceof TokenEmbedding) {
            $dump($token->children, $indent . '    ');
        }
    }
};
$dump((new RuntimeLexerTransformer(skip: []))->transform($result)->lex($source));
```

## Hand-written lexers

Implement `Phplrt\Contracts\Lexer\LexerInterface` when patterns are not enough.
The two ways to plug it into a parser:

1. **As a nested lexer** for one region (heredoc, code block, indented block):
   `$builder->addEmbeddedLexer('name', new MyLexer())` or
   `%lexer name -> { new \App\MyLexer() }` in `.pp3`. It gets the whole source
   and the offset right after the opening token, reads as far as it wants and
   returns its tokens ending with an `EndOfInputToken` at the offset where it
   stopped; the host resumes there. This is the form that survives code
   generation and the safest default.
2. **As the whole lexer** handed to the parser (e.g. a decorator around a built
   lexer that inserts `T_INDENT`/`T_DEDENT`). The parser matches tokens **by id**,
   so every id must be the id the grammar was compiled against.

Rules every implementation must keep: absolute byte offsets, `size` = consumed
bytes, exact `value` (`''` for synthetic zero-width tokens), exactly one
end-of-input token at the end, no state stored on `$this` during `lex()` (the
same instance is reused and may run concurrently), and errors thrown as
`RuntimeExceptionInterface` (extending `LexerRuntimeException` gives you the
source excerpt for free).

Full contract, a runnable INDENT/DEDENT lexer wired into a parser, and an
embedded "read until delimiter" lexer:
[references/custom-lexer.md](references/custom-lexer.md).

## Gotchas

- An unknown token has `id` = last definition index + 1 and `name === null`, not
  `UnknownToken::TOKEN_ID`. Check `$token->channel === Channel::Unknown`.
- Whitespace no definition matches is a hard `UnrecognizedTokenException`, not an
  unknown token - the catch-all is `[^\s]++`.
- Hidden tokens are gone from embeddings too. To see them pass `skip: []`.
- Children ids collide with outer ids; switch on `$child->name`.
- `$token->value` of an embedding is only the opener; slice the source with
  `offset`/`size` to get the whole region.
- The printed form is not the value (whitespace collapsed, truncated).
- Building a lexer (`build()`, `toLexer()`) is a dev-time step; production code
  uses a generated parser or a lexer built once and reused.

## Checklist

- [ ] Consumers type against `LexerInterface`/`TokenInterface` and iterate the
      result as `iterable`.
- [ ] Unknown input is detected by `Channel::Unknown`, and
      `UnrecognizedTokenException` is handled (or whitespace is declared).
- [ ] Position math uses byte offsets (`phplrt-position` for line/column).
- [ ] Nested tokens are read from `TokenEmbedding::$children` by name.
- [ ] A hand-written lexer ends with exactly one `EndOfInputToken`, keeps no
      state on `$this`, emits the ids the parser expects, and throws
      `RuntimeExceptionInterface`.
