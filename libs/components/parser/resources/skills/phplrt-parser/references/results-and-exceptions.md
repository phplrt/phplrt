# Analysis results and parser exceptions

Reference for the `phplrt-parser` skill. Checked against
`Phplrt\Parser\Parser`, `Analysis\*`, `Exception\*` and the parser tests.
Rendering errors as source snippets is `phplrt-error-reporting`; this file is
about what the parser reports.

## `analyze()`

```text
public function analyze(ReadableInterface $source, Mode $mode = Mode::Tolerant): SuccessfulResult|FailureResult
```

It lives on `Phplrt\Parser\Parser`, not on `ParserInterface`. A generated parser
class keeps its `Parser` in `protected $parser` - subclass it and delegate
(see "Extending a generated parser" in `../SKILL.md`).

| Result class | Meaning | Properties |
|---|---|---|
| `SuccessfulResult` | the grammar read the whole source | `value` |
| `PartialResult` (extends `SuccessfulResult`) | the grammar read a leading fragment and stopped | `value`, `token`, `error` |
| `FailureResult` | the grammar read nothing | `value` (always `null`), `token`, `error` |

- `value` is what `parse()` would return for the fragment that was read
  (`Mode::Tolerant`), or `null` in `Mode::SyntaxCheck`, which runs no reducer.
  The mode never changes how much is read.
- `token` is where the reading stopped: for `PartialResult` the first token the
  grammar says nothing about.
- `error` is a `RuntimeExceptionInterface` (normally `UnexpectedTokenException`),
  the very object `parse()` would throw for the same source. It is built only
  when first read, so callers that only care about how far the grammar got pay
  nothing for messages.
- The fragment is the **longest** one, and an iteration that cannot be finished
  is given back whole: for `1 + 2 +` the fragment is `1 + 2` and `token` is the
  trailing `+`, while `error->token` is the end of input.
- What `analyze()` still throws: `ParserSourceException` (source unreadable),
  `LexicalErrorException` (lexer threw), `ParserException` (other lexer failure).
  Catch those around it if the lexer can fail.

Order checks from the most specific class:

```php
use Phplrt\Parser\Analysis\Result\FailureResult;
use Phplrt\Parser\Analysis\Result\PartialResult;
use Phplrt\Parser\Analysis\Result\SuccessfulResult;

function describe(SuccessfulResult|FailureResult $result): string
{
    if ($result instanceof PartialResult) {
        return "read up to offset {$result->token->offset}: " . $result->error->getMessage();
    }

    if ($result instanceof SuccessfulResult) {
        return "read in full";
    }

    throw $result->error;   // FailureResult: rethrow what parse() would have thrown
}
```

### Unfinished vs invalid (prompts, editors)

When the reading broke on the end of input, more input could still complete
the source; when it broke on a real token, it is wrong already:

```php
use Phplrt\Contracts\Lexer\Channel;
use Phplrt\Parser\Analysis\Mode;
use Phplrt\Parser\Analysis\Result\FailureResult;
use Phplrt\Parser\Analysis\Result\PartialResult;
use Phplrt\Parser\Parser;
use Phplrt\Source\StringSource;

/** "ok", "unfinished" (more input could complete it) or "invalid". */
function classify(Parser $parser, string $input): string
{
    $result = $parser->analyze(StringSource::createFromString($input), Mode::SyntaxCheck);

    if (!$result instanceof PartialResult && !$result instanceof FailureResult) {
        return 'ok';
    }

    return $result->error->token->channel === Channel::EndOfInput ? 'unfinished' : 'invalid';
}

// Sum : <T_DIGIT> (::T_PLUS:: <T_DIGIT>)*
// '1 + 2' ok | '1 +' unfinished | '' unfinished | '1 2' invalid | '+' invalid
```

### Reading a leading fragment

A `PartialResult` is the normal outcome when a source holds your language
followed by something else (a template, a front matter block). Read
`$result->value`, then continue from `$result->token->offset` with whatever
handles the rest.

## Exceptions

```text
\Throwable
└── ParserExceptionInterface                 (phplrt/parser-contracts)
    └── RuntimeExceptionInterface            (contract: ->source, ->token, ->length)

\RuntimeException
└── ParserException                          implements ParserExceptionInterface
    ├── UnknownInitialRuleException          withInitial() with an id not in the grammar
    ├── ParserSourceException                the source could not be read
    └── ParserRuntimeException (abstract)    implements RuntimeExceptionInterface
        ├── UnexpectedTokenException         syntax error; ->expected, getCode()
        └── LexicalErrorException            the lexer threw; getPrevious() = lexer exception
```

(Some internal buffer exceptions also extend `ParserException`; they indicate a
bug, not bad input.)

- `->source` - the `ReadableInterface` being parsed. Use `VirtualSource` or
  `FileSource` so printed errors can name a file (`phplrt-source`).
- `->token` - the token the error is about (`name`, `value`, `offset` in bytes,
  `size`). For an unexpected end of input it is the end-of-input token.
- `->length` - `null` for parser errors (size unknown; use `token->size`).
- `(string) $e` - a rendered snippet when `phplrt/exception` is installed,
  otherwise PHP's default exception string.

### Catching by what went wrong

```php
use Phplrt\Contracts\Parser\Exception\ParserExceptionInterface;
use Phplrt\Contracts\Parser\Exception\RuntimeExceptionInterface;
use Phplrt\Parser\Exception\LexicalErrorException;
use Phplrt\Parser\Exception\UnexpectedTokenException;

function parseOrReport(\Phplrt\Contracts\Parser\ParserInterface $parser, \Phplrt\Contracts\Source\ReadableInterface $source): mixed
{
    try {
        return $parser->parse($source);
    } catch (UnexpectedTokenException $e) {
        // input does not match the grammar
    } catch (LexicalErrorException $e) {
        // the lexer refused the input; $e->getPrevious() is the lexer's exception
    } catch (RuntimeExceptionInterface $e) {
        // any other error about this particular source
    } catch (ParserExceptionInterface $e) {
        // setup / infrastructure: unreadable source, unknown start rule, ...
    }

    return null;
}
```

`parse()` re-throws lexer failures as parser exceptions, so a
`catch (\Phplrt\Contracts\Lexer\Exception\LexerExceptionInterface)` around
`parse()` catches nothing. A lexer built by `LexerBuilder` or the pp3 compiler
does not throw on unrecognized input - it emits an *unknown token* that the
parser then reports as `unexpected "#" (unknown token)`. A
`LexicalErrorException` comes from lexers that do throw (for example a
hand-written `LexerInterface` - see `phplrt-lexer`).

## The default message

```text
Syntax error, unexpected <token>[, <expected> expected]
```

- `<token>` is the token printed for humans: `"3" (T_DIGIT)`,
  `"#" (unknown token)`, `end of input`.
- `<expected>` lists what could have been read at the furthest failure point:
  token names, or for anonymous tokens how they are written (`"+"`, a regex).
  At most three are listed, then `(+N more)`:
  `Syntax error, unexpected "1", "+", T_MINUS, T_MUL (+1 more) expected`.
  The full list is `$e->expected` (`list<string>`).
- A hand-assembled `Parser` without an `expectations` table names nothing and
  the message ends after the token.
- The position is the **furthest** token any branch reached before failing.
  Usually that is where the user expects it; occasionally an alternative that
  got further wins the report even if another one was intended.

## Grammar-provided messages

A rule can carry its own message: `@error("...")` in pp3 (`pp3-grammar`),
`->setMessage('...')` in the builder (`phplrt-parser-builder`). When the
reading fails inside that rule after entering it, the message replaces the
default text.

- `getCode()` is the id of the rule carrying the message **plus one**; `0`
  means the default message.
- `$e->expected` is still filled.
- The innermost message wins when several apply. A message on the initial rule
  covers every failure no inner message describes, including a source read
  only in part.
- Where a message can be attached so that it may actually fire is checked
  when the grammar is built (see `phplrt-parser-builder`).

### Placeholders

Written in braces like a PSR-3 log message:

| Placeholder | Replaced by |
|---|---|
| `{token}` | the token printed in full: `"3" (T_DIGIT)`, `end of input` |
| `{name}` | the token name (its numeric id if anonymous) |
| `{value}` | the token text |
| `{offset}` | byte offset |
| `{line}` / `{column}` | position in the source (computed only if used) |
| `{expected}` | short list: `T_OPEN, T_CLOSE, T_COMMA (+1 more)` |
| `{expected_list}` | full list: `T_OPEN, T_CLOSE, T_COMMA or T_NAME` |

- `{{` and `}}` produce literal braces.
- At runtime an unknown placeholder is left as written. The pp3 compiler
  rejects unknown placeholders; the builder does not check them.

Verified example (builder; the `T_DIGIT` reference is the second element of
`::T_PLUS:: <T_DIGIT>`):

```text
$g->addTokenReference($digit)
    ->setMessage('a number is expected after "+" at line {line}, got {token}; {{literal}} {unknown}');
// parse('1 +') => getCode() 7,
// 'a number is expected after "+" at line 1, got end of input; {literal} {unknown}'
```

## `withInitial()`

```text
$parser->withInitial(int $rule): static   // clone starting at another rule
```

- Throws `UnknownInitialRuleException` (`Cannot start the analysis at rule #99,
  which is not defined`) for an id outside the grammar.
- Rule ids are only stable for kept/entry-point rules: use the class constant
  of a generated parser (`#Rule` in pp3) or `ParserBuilderResult::$constants`
  for a builder rule marked `setEntrypoint()`.
