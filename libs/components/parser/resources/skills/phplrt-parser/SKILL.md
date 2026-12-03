---
name: phplrt-parser
description: Runs and extends the phplrt runtime parser (phplrt/parser, phplrt/parser-contracts) - Parser::parse() and analyze(), reducers that build typed AST nodes (what $children holds for concatenation, repetition, alternation, optional and token rules, one-level flattening of nested arrays, Context offsets), partial results and syntax-check mode (SuccessfulResult, PartialResult, FailureResult, Mode), parser exceptions (UnexpectedTokenException, LexicalErrorException, error codes, {token}/{expected} message placeholders), the runtime rule objects (Concatenation, Alternation, Repetition, Optional, Lexeme, Predicate, Adjacency), withInitial(), and extending a generated parser class. Use when a reducer gets an unexpected shape, a syntax error must be caught or reported, input must be checked or read in part, or a generated parser needs extra methods. Grammar authoring is phplrt-parser-builder (PHP) and pp3-grammar (.pp3).
---

# phplrt runtime parser

A phplrt parser takes a source, asks a lexer for tokens, recognizes them
against a grammar and then runs **reducers** bottom-up to build the result.
The runtime object is `Phplrt\Parser\Parser`: a flat list of rule objects
addressed by integer id, a table of reducers, and a few lookup tables. This
skill is about **running** it, **writing reducers** for it, and **handling
what it reports**. Writing the grammar itself is `pp3-grammar` (a `.pp3`
file) or `phplrt-parser-builder` (PHP); turning a grammar into a committed
class is `phplrt-compiler`.

Packages:

- `phplrt/parser-contracts` - `ParserInterface` (`parse()` only) and the two
  exception interfaces. Depend on it when code only *uses* a parser.
- `phplrt/parser` - `Parser`, `Context`, `Grammar\*`, `Analysis\*`,
  `Exception\*`. Part of `phplrt/runtime`: a production dependency.
- Pretty multi-line errors (`echo $e`) need `phplrt/exception`; without it an
  exception prints the plain PHP form. See `phplrt-error-reporting`.

## When to use this skill

- Parsing input with an existing parser (generated class, `Compiler::getParser()`,
  or `ParserBuilder` result) and catching syntax errors.
- A reducer receives an array where a single value was expected (or the reverse),
  or a nested group arrives flattened into its parent.
- Building typed AST nodes with byte offsets.
- Validating input without building anything, reading only the leading fragment
  a grammar describes, or telling "unfinished" from "wrong" for a prompt.
- Adding `analyze()` / extra entry points to a generated parser class.

## Core workflow

Where the parser comes from does not change how it runs. In production it is a
generated class (`new App\Parser\CalcParser()`); the stand-in below is built
with `phplrt-parser-builder`, which is a dev-time tool.

```php
use Phplrt\Lexer\Builder\LexerBuilder;
use Phplrt\Parser\Analysis\Mode;
use Phplrt\Parser\Analysis\Result\FailureResult;
use Phplrt\Parser\Builder\ParserBuilder;
use Phplrt\Parser\Context;
use Phplrt\Parser\Exception\UnexpectedTokenException;
use Phplrt\Parser\Parser;
use Phplrt\Source\StringSource;
use Phplrt\Source\VirtualSource;

// Stand-in for a generated class.  Sum : <T_DIGIT> (::T_PLUS:: <T_DIGIT>)*  reduced to an int
function createParser(): Parser
{
    $lexer = new LexerBuilder();
    $digit = $lexer->addPattern('\d++', 'T_DIGIT');
    $plus = $lexer->addValue('+', 'T_PLUS');
    $lexer->addPattern('\s++')->hide();

    $g = new ParserBuilder();
    $number = $g->addTokenReference($digit);
    $g->setInitialRule($g->addConcatenation([
        $number,
        $g->addRepetition($g->addConcatenation([$g->addTokenReference($plus)->skip(), $number])),
    ])->setReducer(static fn(Context $ctx, array $tokens): int
        => \array_sum(\array_map(static fn($t): int => (int) $t->value, $tokens))));

    $result = $lexer->build();

    return $g->build($result)->toParser($result->toLexer());
}

$parser = createParser();

// 1. parse(): the whole source, or an exception
echo $parser->parse(StringSource::createFromString('1 + 2 + 3'));   // 6

try {
    $parser->parse(VirtualSource::createFromString('expr.txt', '1 + 2 3'));
} catch (UnexpectedTokenException $e) {
    echo $e->getMessage();            // Syntax error, unexpected "3" (T_DIGIT), T_PLUS expected
    echo $e->token->offset;           // 6
    echo \implode(',', $e->expected); // T_PLUS
}

// 2. analyze(): a syntax error is a result, not an exception
$result = $parser->analyze(StringSource::createFromString('1 + 2 + '));
$result::class;                  // Phplrt\Parser\Analysis\Result\PartialResult
$result->value;                  // 3 - built from the longest fragment, "1 + 2"
$result->token->offset;          // 6 - the dangling "+", where the fragment ends
$result->error->getMessage();    // Syntax error, unexpected end of input, T_DIGIT expected

$check = $parser->analyze(StringSource::createFromString('+'), Mode::SyntaxCheck);
$check instanceof FailureResult; // true; ->value is null in SyntaxCheck mode
```

How `createParser()` is written is `phplrt-parser-builder`'s topic; any
`ParserInterface` behaves the same for `parse()`. `analyze()` and
`withInitial()` exist on `Phplrt\Parser\Parser` only - see
[Extending a generated parser](#extending-a-generated-parser).

## `parse()` and `analyze()`

| Call | Returns | Syntax error |
|---|---|---|
| `parse($source)` | the reduced value of the initial rule | throws `UnexpectedTokenException` |
| `analyze($source, Mode::Tolerant)` (default) | `SuccessfulResult` / `PartialResult` / `FailureResult` with `value` built | carried in `$result->error` |
| `analyze($source, Mode::SyntaxCheck)` | same classes, `value` always `null`, no reducer runs | carried in `$result->error` |

- `parse()` succeeds only if the grammar reads the **whole** source. Trailing
  input is an error, not a stopping point. Tokens on a hidden channel, or on a
  user channel the grammar never asks for, do not count as trailing input.
- `PartialResult extends SuccessfulResult`. Test for `PartialResult` **before**
  `SuccessfulResult`, or use `instanceof PartialResult` alone.
- `$result->error` is the **same** exception `parse()` would throw, built
  lazily on first access. `throw $result->error;` is a valid way to turn an
  analysis back into a failure.
- `analyze()` still **throws** when the source cannot be read or the lexer
  itself fails (`ParserSourceException`, `LexicalErrorException`,
  `ParserException`). Only *syntax* errors become results.

Details, the greedy-fragment rule and a REPL "keep reading" loop:
[references/results-and-exceptions.md](references/results-and-exceptions.md).

## Reducers - what `$children` holds

A reducer is `callable(Context $ctx, mixed $children): mixed`, attached to a rule
id. Its return value replaces the rule's value for the rule above. The shape of
`$children` depends on the **kind of rule**, never on the input:

| Rule kind | `$children` |
|---|---|
| Concatenation, Repetition (sequences) | a flat `list` of the children's values - always an array, even for one match |
| Repetition that matched zero times | `[]` |
| Lexeme (token) | the `TokenInterface` |
| Alternation | the value of the branch that matched - a token, an object, or the array of a sequence branch |
| Optional | the inner value, or `[]` when absent (not `null`) |

Rules (all verified against `TraceReducer`):

1. **A skipped token leaves no slot.** `::T_X::` in pp3 / `->skip()` in the
   builder / `new Lexeme($id, keep: false)` reads the token and adds nothing.
   A kept token without a reducer arrives as the raw token.
2. **Arrays are flattened one level into a parent sequence.** A child whose
   value is an array is spliced into its parent's list. `[]` therefore
   vanishes, and `['a', 'b']` from a nested sequence becomes two siblings.
3. **Return an object (or a scalar) to keep a group together.** Only arrays are
   spliced. Wrapping in one more array (`return [$children];`) also survives,
   because the splice is exactly one level deep.
4. **Returning `null` means "no change"**: the rule keeps the value it had
   before the reducer. `false`, `0`, `''` are real values.
5. **A rule without a reducer passes its value through** - a sequence without a
   reducer is just a flat list its parent will splice.

Verified with `Pair : T_WORD T_WORD` inside `Line : Pair T_WORD`, input `a b c`:

| `Pair` reducer returns | `Line` value |
|---|---|
| `$children` | `["a","b","c"]` |
| `[$children]` | `[["a","b"],"c"]` |
| `(object) ['pair' => $children]` | `[{"pair":["a","b"]},"c"]` |
| `null` | `["a","b","c"]` |
| `false` | `[false,"c"]` |
| `[]` | `["c"]` |

Full walkthrough, typed AST folding, alternation pitfalls:
[references/reducers.md](references/reducers.md).

## `Context`

```php
$reducer = static function (\Phplrt\Parser\Context $ctx, mixed $children): mixed {
    $ctx->rule;   // int - id of the rule being reduced
    $ctx->begin;  // int - byte offset of the first KEPT token of the rule
    $ctx->length; // int - bytes up to the end of its last kept token
    $ctx->source; // ReadableInterface being parsed

    return null;  // null = keep the value unchanged
};
```

- Offsets are **bytes**, not characters. Line/column: `phplrt-position`.
- Only kept tokens count: in `::T_OPEN:: Expr ::T_CLOSE::` the span is the
  span of `Expr`. A rule that kept nothing has `length` 0 at the position the
  reading had reached.
- **One `Context` object is reused for every reduction.** Read the fields you
  need; never store `$ctx` in a node - it will show the last rule reduced.
- `.pp3` shorthands such as `$offset`, `$end`, `$content` are expanded by the
  pp3 compiler; they do not exist in a builder `PhpCodeReducer` or a closure.

## Errors in one screen

```text
ParserExceptionInterface (contract)            <- catch-all for anything a parser throws
└── ParserException (\RuntimeException)        <- setup/infrastructure: unknown initial rule,
    │                                             unreadable source, other lexer failures
    └── ParserRuntimeException (abstract)      <- implements RuntimeExceptionInterface:
        │                                         ->source, ->token, ->length (null)
        ├── UnexpectedTokenException           <- the syntax error; ->expected (list of names)
        └── LexicalErrorException              <- the lexer threw while splitting the source;
                                                  getPrevious() is the lexer exception
```

- A lexer error inside `parse()` is re-thrown as a **parser** exception.
  `catch (LexerExceptionInterface)` around `parse()` does not catch it; catch
  `LexicalErrorException` or `RuntimeExceptionInterface` (parser contract).
- A builder- or pp3-generated lexer does not throw on unknown input: it emits
  an *unknown token*, and the parser reports
  `Syntax error, unexpected "#" (unknown token), ...`.
- The reported token is the **furthest** position any branch reached, not where
  the last alternative gave up.
- A grammar-provided message (`@error(...)` in pp3, `setMessage()` in the
  builder) replaces the default text, may use `{token}`, `{name}`, `{value}`,
  `{offset}`, `{line}`, `{column}`, `{expected}`, `{expected_list}`, and sets
  `getCode()` to *rule id + 1* (0 means "default message").

More: [references/results-and-exceptions.md](references/results-and-exceptions.md).

## Extending a generated parser

A class produced by `phplrt-compiler` **does not extend `Parser`**. It
implements `ParserInterface`, builds a `Phplrt\Parser\Parser` in its
constructor and keeps it in `protected $parser`. It exposes `parse()` and one
`public const` per token and per kept (`#`) rule. Subclass it to add the rest:

```php
use Phplrt\Contracts\Source\ReadableInterface;
use Phplrt\Parser\Analysis\Mode;
use Phplrt\Parser\Analysis\Result\FailureResult;
use Phplrt\Parser\Analysis\Result\SuccessfulResult;

/** @template-extends \App\CalcParser<int> */
final class Calculator extends \App\CalcParser
{
    public function analyze(ReadableInterface $source, Mode $mode = Mode::Tolerant): SuccessfulResult|FailureResult
    {
        return $this->parser->analyze($source, $mode);
    }

    public function parseNumber(ReadableInterface $source): mixed
    {
        // "#Number" in the grammar => self::Number constant
        return $this->parser->withInitial(self::Number)->parse($source);
    }
}
```

- By default the generated class is declared `readonly` when the target PHP
  is 8.2+ (`@readonly` docblock on 8.1). A subclass of a readonly class must be
  `readonly` too: `final readonly class Calculator extends ...`.
- Reducers are generated as `private static` methods bound in the constructor;
  a subclass cannot override them. Change the grammar and regenerate instead.
- `withInitial($id)` returns a clone; the original keeps its start rule. An id
  outside the grammar throws `UnknownInitialRuleException`. The rule must be
  kept (`#Rule` in pp3, `setEntrypoint()` in the builder) or the optimizer may
  inline it and there is no constant to pass.

## Gotchas

- **Ordered choice.** Alternatives are tried in order, first match wins, no
  "longest match": `"a" | "a" "b"` never reads `a b`. Put the longer one first.
- **No backtracking into a finished repetition or optional.** `T_A* T_A` never
  matches; an optional that can eat a token will eat it even if a later rule
  needed it.
- **A nullable first alternative wins everywhere.** In `T_A* | T_B` the empty
  repetition matches on `b`, and the parse fails on the leftover `b`.
- **Left recursion is rejected at build time**; write `X (op X)*` and fold in
  the reducer.
- **Reducers run after recognition**, only on the winning branches. They cannot
  influence parsing; `Mode::SyntaxCheck` runs none.
- **Compare tokens by `$token->id`** (generated classes have `T_*` constants),
  not by `name` - a token may have no name.
- **Absent optional is `[]`**, not `null`. Check with `$x === []` or
  `instanceof`, not `?? `.
- **Concatenation `$children` is always an array.** An `is_array()` guard in a
  sequence reducer is dead code; the varying shape belongs to *alternations*.
- **Context is shared** (see above); copy `begin`/`length` into your node.
- Long or untrusted inputs: the trace is held in memory until reduction ends.

## Checklist

- [ ] Production code depends on `phplrt/runtime` (or `phplrt/parser`) only; the
      parser is a generated class, not built per request.
- [ ] Every sequence reducer returns an object or scalar (or deliberately `[$x]`)
      if its parent must see it as one value.
- [ ] Optional values tested with `=== []`, not `=== null`.
- [ ] Nodes store `$ctx->begin` / `$ctx->length`, never `$ctx`.
- [ ] Syntax errors caught as `UnexpectedTokenException` /
      `RuntimeExceptionInterface`; lexer failures expected as `LexicalErrorException`.
- [ ] Sources wrapped in `VirtualSource`/`FileSource` when errors must name a file.
- [ ] `PartialResult` checked before `SuccessfulResult`.
- [ ] Entry points used with `withInitial()` are kept rules with a constant.

## References

- [references/reducers.md](references/reducers.md) - value shapes in depth,
  flattening, typed AST folding, alternation pitfalls.
- [references/results-and-exceptions.md](references/results-and-exceptions.md) -
  `analyze()`, result classes, exceptions, messages, codes, placeholders.
- [references/runtime-grammar.md](references/runtime-grammar.md) - the
  `Grammar\*` rule objects, constructing a `Parser` by hand, PEG semantics,
  channels, prediction tables.

Related skills: `pp3-grammar`, `phplrt-parser-builder`, `phplrt-compiler`,
`phplrt-lexer`, `phplrt-source`, `phplrt-position`, `phplrt-error-reporting`.
