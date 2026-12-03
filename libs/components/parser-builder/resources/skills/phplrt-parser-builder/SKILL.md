---
name: phplrt-parser-builder
description: Assembles a phplrt grammar in PHP with ParserBuilder (phplrt/parser-builder) - token references, concatenation, alternation, optional, repetition (name is the 4th argument, max before min), predicates, adjacency, named rules and forward references, recursion, setInitialRule, reducers (closures vs PhpCodeReducer), error messages, build($lexerResult)->toParser($lexer), and generating a class from the result. Explains build-time errors and fixes (left recursion, unknown or hidden token, undefined reference, duplicate name, empty production, misplaced adjacency, unreportable message), PEG semantics, what the optimizer inlines or merges, entry points and rule constants, logging and custom passes. Use when writing or debugging a grammar in PHP, when build() throws CompilationFailedException, when the parser starts at the wrong rule, or when choosing between the builder and a .pp3 file. Reducer value shapes: phplrt-parser; DSL: pp3-grammar.
---

# phplrt parser builder

`ParserBuilder` describes a grammar as PHP objects and compiles it into the
flat, table-driven `Phplrt\Parser\Parser` that `phplrt-parser` runs. It
resolves references, validates the grammar, optimizes it and computes the
prediction tables. The `.pp3` compiler (`phplrt-compiler`) uses this same
builder internally, so everything here also explains pp3 build errors.

**It is a dev-time tool.** `build()` re-validates and re-optimizes the whole
grammar on every call. Ship a generated class (`phplrt-compiler`) and depend
only on `phplrt/runtime` in production. Keep a builder at runtime only when
the grammar is genuinely assembled at runtime (plugins, config), and then build
it once and cache the parser.

Prefer a `.pp3` file (`pp3-grammar`) when the grammar is known ahead of time:
it is shorter, its reducers can use `$offset`/`$end`/... shorthands, error
positions point into the grammar file, and it generates directly. Use the
builder when the grammar is data-driven or when writing tooling around grammars.

Packages: `phplrt/parser-builder` (requires `phplrt/lexer-builder`,
`phplrt/parser`, `phplrt/exception`, `psr/log`). Install with `--dev` unless
the parser is built at runtime. Tokens come from `LexerBuilder`
(`phplrt-lexer-builder`).

## When to use this skill

- Writing a grammar in PHP, or porting one between PHP and `.pp3`.
- `build()` throws `CompilationFailedException` / `ParserCompilerException`.
- The parser accepts the wrong input, starts at the wrong rule, or a named rule
  "disappeared" from `constants`.
- Adding error messages, entry points, logging or a custom validation pass.

## Core workflow

```php
use Phplrt\Contracts\Lexer\TokenInterface;
use Phplrt\Lexer\Builder\LexerBuilder;
use Phplrt\Parser\Builder\ParserBuilder;
use Phplrt\Parser\Context;
use Phplrt\Source\StringSource;

interface Node {}
final class Num implements Node {
    public function __construct(public readonly int $offset, public readonly int $value) {}
}
final class Binary implements Node {
    public function __construct(public readonly string $op, public readonly Node $left, public readonly Node $right) {}
}

// ---- tokens (phplrt-lexer-builder) ----
$lexer = new LexerBuilder();
$tNum   = $lexer->addPattern('\d++', 'T_NUMBER');
$tPlus  = $lexer->addValue('+', 'T_PLUS');
$tMinus = $lexer->addValue('-', 'T_MINUS');
$tOpen  = $lexer->addValue('(', 'T_OPEN');
$tClose = $lexer->addValue(')', 'T_CLOSE');
$lexer->addPattern('\s++', 'T_WHITESPACE')->hide();

// ---- grammar ----
$g = new ParserBuilder();

// Number : <T_NUMBER>
$number = $g->addTokenReference($tNum, 'Number')
    ->setReducer(static fn(Context $ctx, TokenInterface $t): Num => new Num($ctx->begin, (int) $t->value));

// Term : Number | ::T_OPEN:: Expression ::T_CLOSE::
$term = $g->addAlternation([
    $number,
    $g->addConcatenation([
        $g->addTokenReference($tOpen)->skip(),
        $g->addRuleReference('Expression'),               // defined below
        $g->addTokenReference($tClose)->skip()->setMessage('")" expected, got {token}'),
    ]),
], 'Term');

// Expression : Term ((<T_PLUS> | <T_MINUS>) Term)*
$expression = $g->addConcatenation([
    $term,
    $g->addRepetition($g->addConcatenation([
        $g->addAlternation([$g->addTokenReference($tPlus), $g->addTokenReference($tMinus)]),
        $term,
    ])),
], 'Expression')->setReducer(static function (Context $ctx, array $children): Node {
    $node = \array_shift($children);                      // [Node, Token, Node, Token, Node...]
    while ($children !== []) {
        $op = \array_shift($children);
        $node = new Binary($op->value, $node, \array_shift($children));
    }
    return $node;
});

$g->setInitialRule($expression);                         // ALWAYS set it explicitly

// ---- build (dev-time) ----
$lexerResult = $lexer->build();
$parser = $g->build($lexerResult)->toParser($lexerResult->toLexer());

$ast = $parser->parse(StringSource::createFromString('1 + (2 - 3) - 4'));
// Binary('-', Binary('+', Num 1, Binary('-', Num 2, Num 3)), Num 4)

try {
    $parser->parse(StringSource::createFromString('1 + (2'));
} catch (\Phplrt\Parser\Exception\UnexpectedTokenException $e) {
    echo $e->getMessage();                               // ")" expected, got end of input
}
```

- Pass the **same** `LexerBuilderResult` to `build()` (token references are
  resolved against it) and its runtime lexer (`toLexer()`) to `toParser()`.
- Every `add*()` returns the definition it created and registers it in the
  builder; definitions are plain objects you can reuse in several places.
- `build()` copies the definitions, so it can be called repeatedly and the
  definitions can still be changed afterwards.

## API at a glance

| Method | Signature (defaults) | pp3 |
|---|---|---|
| `addTokenReference` | `(TokenDefinition\|string\|int $token, ?string $name = null)` | `<T_X>` |
| `addConcatenation` | `(array $rules = [], ?string $name = null)` | `a b c` |
| `addAlternation` | `(array $rules = [], ?string $name = null)` | `a \| b` |
| `addOptional` | `(RuleDefinition $rule, ?string $name = null)` | `a?` |
| `addRepetition` | `(RuleDefinition $rule, int\|float $max = INF, int $min = 0, ?string $name = null)` | `a*` `a+` `a{n,m}` |
| `addPredicate` | `(RuleDefinition $rule, bool $isExpected = true, ?string $name = null)` | `&a` / `!a` |
| `addAdjacency` | `(bool $isExpected = true, ?string $name = null)` | `~` (`isExpected: false` has no pp3 spelling) |
| `addRuleReference` | `(RuleDefinition\|string $rule)` | `Name()` |
| `setInitialRule` | `(RuleDefinition $rule)` | `%pragma root` |
| `build` | `(LexerBuilderResult $lexer): ParserBuilderResult` | |

**`addRepetition` takes `$max` before `$min`.** `addRepetition($x, 1)` is
`x{0,1}`, not `x+`. Always use named arguments: `addRepetition($x, min: 1)`,
`addRepetition($x, min: 2, max: 5, name: 'Pairs')`.

Arrays passed to `addConcatenation`/`addAlternation` must hold
`RuleDefinition` objects; a token name string there is a `TypeError` at build
time - wrap it with `addTokenReference('T_X')`.

Definition setters (all fluent):

| On | Methods |
|---|---|
| every rule | `setName(?string)`, `setAnonymous()`, `setReducer(callable\|ReducerInterface\|null)`, `setMessage(?string)`, `setEntrypoint(bool = true)` |
| token reference | `skip()` (read, no value - pp3 `::T_X::`), `keep()` (default), `setKept(bool)` |
| predicate, adjacency | `expect()`, `reject()`, `setExpected(bool)` |
| concatenation, alternation | `addRule(RuleDefinition)`, `setRules(array)` |
| repetition | `setMin(int)`, `setMax(int\|float)`, `setRule()`; optional: `setRule()` |

## The initial rule - set it explicitly

Without `setInitialRule()` the grammar starts at the **first rule added to the
builder**. PHP evaluates arguments first, so in
`$g->addConcatenation([$g->addTokenReference('T_A'), ...])` the first rule added
is the *token reference*: the parser then accepts a single `T_A` and every other
rule is silently dropped as unreachable. Symptom:
`Syntax error, unexpected "+" (T_PLUS)` on input that should be valid.

## Recursion and forward references

Two ways to refer to a rule that does not exist yet: by name with
`addRuleReference('Expression')` (resolved at build time, as in the core
workflow), or by object - create the container first and fill it later:

```php
use Phplrt\Lexer\Builder\LexerBuilder;
use Phplrt\Parser\Builder\ParserBuilder;
use Phplrt\Parser\Context;
use Phplrt\Source\StringSource;

$lexer = new LexerBuilder();
$tNum = $lexer->addPattern('\d++', 'T_NUM');
$tOpen = $lexer->addValue('[', 'T_OPEN');
$tClose = $lexer->addValue(']', 'T_CLOSE');
$lexer->addPattern('\s++')->hide();

$g = new ParserBuilder();
$number = $g->addTokenReference($tNum)->setReducer(static fn(Context $c, $t): int => (int) $t->value);

// Value : Number | List ;   List : "[" Value* "]"
$value = $g->addAlternation([], 'Value');
$list = $g->addConcatenation([
    $g->addTokenReference($tOpen)->skip(),
    $g->addRepetition($value),
    $g->addTokenReference($tClose)->skip(),
], 'List')->setReducer(static fn(Context $c, array $items): array => [$items]); // [..] keeps nesting
$value->setRules([$number, $list]);

$g->setInitialRule($value);
$r = $lexer->build();
$g->build($r)->toParser($r->toLexer())->parse(StringSource::createFromString('[1 [2 3] [] 4]'));
// [[1, [2, 3], [], 4]]  - the top level is still wrapped once by the List reducer
```

A name that nothing defines fails the build (`refers to the rule named
"Missing", which has not been defined`). Recursion must consume a token before
re-entering the same rule; see left recursion below.

## Reducers

`setReducer()` accepts:

- a **callable** (`callable(Context $ctx, mixed $children): mixed`) - wrapped in
  `CallableReducer`. Runs in memory only; a grammar with closures cannot be
  generated into a class (`UnsupportedReducerException`).
- a **`PhpCodeReducer('return ...;')`** - a function body with `$ctx` and
  `$children` in scope. Compiled with `eval()` by `toParser()` (a syntax error
  surfaces there, as `ParserCompilerException: The reducer of the rule Num
  cannot be compiled: ...`) and written verbatim into generated classes. The pp3
  shorthands (`$offset`, `$end`, ...) do **not** exist here: use `$ctx->begin`.
  Use fully qualified class names.

What `$children` contains for each rule kind (flat arrays for sequences, a
single value for alternation/optional/token, one-level flattening of nested
arrays, `null` = keep value) is documented in **`phplrt-parser`**. Two
builder-specific notes:

- `->skip()` on a token reference removes its slot from the parent's array.
- A reducer pins its rule: the optimizer never inlines or merges a rule that
  has one.

## Error messages

`setMessage('...')` replaces the default syntax error when the reading fails
*inside* that rule after it was entered. Placeholders (`{token}`, `{expected}`,
`{line}`, ...) and error codes are described in `phplrt-parser`. Placement
rules, enforced at build time:

- Put it on an element **after** the token that commits the rule:
  `[ ::T_OPEN::, Expr, ::T_CLOSE:: @message ]`, not on `T_OPEN`.
- Not on the first token of a sequence or of an alternative (the rule is
  rejected by that very token before it is entered).
- Not on something that always matches (optional, `min: 0` repetition), not
  inside a repetition, not inside a predicate.
- A message on the initial rule (or an entry point) is always allowed and
  covers any failure inner messages do not describe.
- The builder does not validate placeholder names (the pp3 compiler does).

## Build-time checks - quick fixes

| Message starts with | Fix |
|---|---|
| `Rule X is left recursive: X -> ... -> X` | rewrite `X : X op Y` as `X : Y (op Y)*`; also check optional/nullable rules in front of the recursion |
| `... refers to the token, which is not recognized by the lexer` | token name typo, or the token belongs to another `LexerBuilder` |
| `... refers to the hidden token ...` | the token is `->hide()`n; un-hide it or use a channel (`phplrt-lexer-builder`) |
| `... refers to the rule named "N", which has not been defined` | add a rule with that name or fix the reference |
| `Rule name of X is not unique` | two definitions share a name |
| `Rule X = () must refer to at least one rule` | empty concatenation/alternation |
| `... cannot be repeated from 3 to 1 times` | `min > max` - usually the swapped `addRepetition` arguments |
| `... only looks at what comes next, so it builds nothing to reduce` | remove the reducer from the predicate |
| `Rule ~ ...` | misplaced adjacency - see the reference |
| `... can never report the message it carries: ...` | move the message (rules above) |
| `The reducer of the rule N cannot be compiled` (at `toParser()`) | PHP syntax error in a `PhpCodeReducer` |

Full list with causes, verified outputs and fixes:
[references/build-errors.md](references/build-errors.md).

## What the optimizer does to your grammar

The builder rewrites the grammar without changing what it accepts or what the
reducers receive. Visible consequences:

- **Named rules without a reducer may disappear.** Single-child wrappers are
  replaced by their child, nested concatenations are joined, identical rules are
  merged, repeated alternatives are dropped, unreachable rules are removed. A
  rule removed this way has no entry in `ParserBuilderResult::$constants` and
  no constant in a generated class.
- **`setEntrypoint()` pins a rule**: it is kept, never inlined or merged, kept
  even if unreachable from the initial rule, and gets a constant - use it for
  every rule you pass to `withInitial()`. A rule with a reducer or a message is
  also never merged.
- The builder never warns about PEG traps (an alternative that can never win,
  a nullable first alternative); it only drops *identical* repeated alternatives.

Details, logging and custom passes:
[references/optimizer-and-passes.md](references/optimizer-and-passes.md).

## Generating a class from a builder grammar

With `phplrt/compiler` installed (dev), a builder result can be written down
like a pp3 grammar - all reducers must be `PhpCodeReducer`:

```php
use Phplrt\Compiler\CompilerResult;
use Phplrt\Compiler\Generator\GeneratedOutput;
use Phplrt\Lexer\Builder\LexerBuilder;
use Phplrt\Parser\Builder\Definition\Reducer\PhpCodeReducer;
use Phplrt\Parser\Builder\ParserBuilder;
use Phplrt\Source\StringSource;

$lexer = new LexerBuilder();
$digit = $lexer->addPattern('\d++', 'T_DIGIT');
$plus = $lexer->addValue('+', 'T_PLUS');
$lexer->addPattern('\s++', 'T_WHITESPACE')->hide();

$g = new ParserBuilder();
$number = $g->addTokenReference($digit, 'Number')
    ->setReducer(new PhpCodeReducer('return (int) $children->value;'));
$sum = $g->addConcatenation([
    $number,
    $g->addRepetition($g->addConcatenation([$g->addTokenReference($plus)->skip(), $number])),
], 'Sum')->setReducer(new PhpCodeReducer('return \array_sum($children);'));
$g->setInitialRule($sum);

$lexerResult = $lexer->build();
$parserResult = $g->build($lexerResult);

// the same result runs in memory (PhpCodeReducer is eval()'d) ...
echo $parserResult->toParser($lexerResult->toLexer())->parse(StringSource::createFromString('1 + 2 + 3')); // 6

// ... or is written down as a class that needs only phplrt/runtime
(new GeneratedOutput(new CompilerResult($lexerResult, $parserResult)))
    ->withNamespaceName('App\Parser')
    ->withClassName('SumParser')
    ->save(__DIR__ . '/SumParser.php');

require __DIR__ . '/SumParser.php';
echo (new \App\Parser\SumParser())->parse(StringSource::createFromString('1 + 2 + 3')); // 6
```

Constants are emitted for tokens and entry points; see `phplrt-compiler` for
the output options and `phplrt-parser` for extending the generated class.

## Gotchas

- **Initial rule defaults to the first rule added** - usually a leaf. Call
  `setInitialRule()`.
- **`addRepetition($rule, $max, $min, $name)`** - use named arguments.
- **Ordered choice**: `a | a b` never reads `a b`; longest/most specific first.
- **Greedy, no give-back**: `a* a` never matches; a nullable alternative placed
  first wins on every input (`a* | b` fails on `b`).
- **Shared definitions are shared everywhere**: `setMessage()`, `skip()` or a
  reducer on a definition reused in several places applies to all of them.
  Create a separate `addTokenReference()` for the one place that needs it.
- **Unreachable rules are dropped silently** (logged at `info`), including
  their errors - a broken rule nobody reaches does not fail the build.
- **Closures cannot be generated**; use `PhpCodeReducer` if the grammar will
  ever be written into a class.
- **Error snippets of builder exceptions** point at the builder's own PHP
  source (rules built in PHP have no grammar file position); read
  `getMessage()`.
- **Building per request is expensive**: `build()` re-runs every pass and
  `toParser()` `eval()`s each `PhpCodeReducer`. Build once and keep the
  `Parser` - or better, generate it.

## Checklist

- [ ] `setInitialRule()` called with the top rule.
- [ ] `addRepetition()` called with named `min:` / `max:` / `name:`.
- [ ] Punctuation references use `->skip()`; only tokens a reducer reads are kept.
- [ ] Rules used with `withInitial()` marked `setEntrypoint()` and read from
      `$result->constants`.
- [ ] Messages placed after the committing token, not inside repetitions/optionals.
- [ ] Reducers return typed objects (see `phplrt-parser` for flattening).
- [ ] `PhpCodeReducer` used if the grammar will be generated.
- [ ] Production path uses a generated class, not `build()`.

## References

- [references/build-errors.md](references/build-errors.md) - every build-time
  error with a reproducer and fix.
- [references/optimizer-and-passes.md](references/optimizer-and-passes.md) -
  pass pipeline, optimizer rewrites, entry points, `ParserBuilderResult`,
  logging, custom compiler and analysis passes.

Related skills: `phplrt-parser`, `pp3-grammar`, `phplrt-compiler`,
`phplrt-lexer-builder`, `phplrt-lexer`, `phplrt-error-reporting`.
