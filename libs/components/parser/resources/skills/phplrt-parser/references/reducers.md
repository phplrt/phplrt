# Reducers in depth

Reference for the `phplrt-parser` skill. Everything here was checked against
`Phplrt\Parser\Internal\Reduction\TraceReducer` and run on PHP 8.4.

## How reduction works

1. The parser first **recognizes** the whole source and writes a trace: rule
   opened, tokens read, rule closed. A branch that fails leaves nothing.
2. Then it walks the trace once, left to right. When a rule closes, its
   children's values are collected, the rule's reducer (if any) runs, and the
   result replaces the children in the parent's list.

Consequences:

- A reducer never sees a rejected branch: no wasted work, no side effects from
  a branch that lost.
- A reducer cannot steer parsing (it cannot reject a match or look ahead). Put
  such decisions in the grammar (predicates, ordered alternatives).
- `analyze($source, Mode::SyntaxCheck)` never runs reducers.
- The value returned by the initial rule is what `parse()` returns. A grammar
  that reduced nothing returns the kept tokens as a list (or a single token).

## The signature

```text
callable(\Phplrt\Parser\Context $ctx, mixed $children): mixed
```

- In a `.pp3` grammar the body after `->` is that function's body, with extra
  variables (`$offset`, `$end`, `$source`, `$content`...) expanded by the pp3
  compiler - see `pp3-grammar`.
- In the builder, `setReducer()` takes a closure (in-memory only) or a
  `PhpCodeReducer` (PHP code string, can be generated) - see
  `phplrt-parser-builder`. Only `$ctx` and `$children` exist there.
- In a generated class every reducer is a `private static function reduce<Rule>()`.

## Value shape per rule kind - a live trace

A spy reducer on every rule kind, returning `null` so values stay untouched:

```php
use Phplrt\Lexer\Builder\LexerBuilder;
use Phplrt\Parser\Builder\ParserBuilder;
use Phplrt\Parser\Context;
use Phplrt\Source\StringSource;

$spy = static fn(string $rule) => static function (Context $ctx, mixed $children) use ($rule): mixed {
    $show = static fn(mixed $v): mixed => $v instanceof \Phplrt\Contracts\Lexer\TokenInterface ? $v->value : $v;
    echo \str_pad($rule, 12), \json_encode(\is_array($children) ? \array_map($show, $children) : $show($children)),
        "  begin={$ctx->begin} length={$ctx->length}\n";

    return null;
};

$lexer = new LexerBuilder();
$num = $lexer->addPattern('\d++', 'T_NUM');
$comma = $lexer->addValue(',', 'T_COMMA');
$semi = $lexer->addValue(';', 'T_SEMI');
$lexer->addPattern('\s++')->hide();

$g = new ParserBuilder();
$n = $g->addTokenReference($num)->setReducer($spy('Lexeme'));
$pair = $g->addConcatenation([$n, $g->addTokenReference($comma), $n])->setReducer($spy('Concat'));
$pairSkip = $g->addConcatenation([$n, $g->addTokenReference($comma)->skip(), $n])->setReducer($spy('Concat/skip'));
$alt = $g->addAlternation([$pairSkip, $n])->setReducer($spy('Alternation'));
$opt = $g->addOptional($g->addTokenReference($semi))->setReducer($spy('Optional'));
$rep = $g->addRepetition($n)->setReducer($spy('Repetition'));

$g->setInitialRule($g->addConcatenation([$pair, $alt, $opt, $rep])->setReducer($spy('Root')));

$result = $lexer->build();
$parser = $g->build($result)->toParser($result->toLexer());

$parser->parse(StringSource::createFromString('1,2 5 7 8'));
$parser->parse(StringSource::createFromString('1,2 3,4;'));
```

Output for `1,2 5 7 8`:

```text
Lexeme      "1"  begin=0 length=1
Lexeme      "2"  begin=2 length=1
Concat      ["1",",","2"]  begin=0 length=3      <- kept comma has a slot
Lexeme      "5"  begin=4 length=1
Alternation "5"  begin=4 length=1                <- branch was a token: single value
Optional    []  begin=5 length=0                 <- absent optional is [] (not null)
Lexeme      "7"  begin=6 length=1
Lexeme      "8"  begin=8 length=1
Repetition  ["7","8"]  begin=6 length=3
Root        ["1",",","2","5","7","8"]  begin=0 length=9   <- children spliced in
```

Output for `1,2 3,4;`:

```text
Concat/skip ["3","4"]  begin=4 length=3          <- skipped comma has no slot
Alternation ["3","4"]  begin=4 length=3          <- branch was a sequence: an array
Optional    ";"  begin=7 length=1
Repetition  []  begin=8 length=0                 <- zero iterations
Root        ["1",",","2","3","4",";"]  begin=0 length=8
```

Read it as:

- **Sequences** (`Concatenation`, `Repetition` - the classes implementing
  `Grammar\SequenceInterface`) always get a `list`, even for zero or one item.
- **Everything else** (`Alternation`, `Optional`, `Lexeme`) gets exactly one
  value: whatever its single child produced, or `[]` if nothing was produced.
- **An alternation's value depends on the branch.** Above, the same rule gets a
  token once and an array once. Give each branch a reducer returning the same
  type (or an object), or handle both shapes in the alternation's reducer.
- Values reach the parent **after** splicing: `Root` received six flat values
  from four children.

## Flattening rules

When a sequence closes, each child value is appended to its list; if the value
is an array, its elements are appended instead (exactly one level):

| Child value | Lands in the parent list as |
|---|---|
| token / object / scalar / `false` | one element |
| `['a', 'b']` | two elements `'a'`, `'b'` |
| `[]` | nothing |
| `[['a', 'b']]` | one element `['a', 'b']` |

Only **sequence** parents splice. An alternation or optional above an array
passes the array through untouched (and the next sequence up splices it).

Ways to keep a group intact, in order of preference:

1. Return a typed object: `return new PairNode($children[0], $children[1]);`
2. Return a scalar if that is what the group means.
3. Return `[$children]` when you really want a nested array.

## `null` means "no change"

The reducer result is applied as `$reducer($ctx, $value) ?? $value`. A reducer
returning `null` (or `void`) leaves the rule's value as it was - useful for
logging or validation side effects. There is no way to make a rule produce
`null`; return `[]` to make it vanish from a parent sequence, or a dedicated
null-object.

## Positions (`Context`)

- `begin` is the byte offset of the first **kept** token the rule read,
  `length` reaches to the end of its last kept token. Skipped tokens
  (`::T_X::`, `->skip()`) do not count, so a parenthesized expression's span is
  that of its content.
- A rule that kept nothing (empty optional, zero repetitions) has `length` 0
  and `begin` at the position the reading had reached.
- Offsets are bytes. Convert to line/column with `phplrt-position`
  (`(new \Phplrt\Position\PositionFactory())->createFromOffset($ctx->source, $ctx->begin)`),
  read the matched text with `$ctx->source->read($ctx->begin, $ctx->length)`
  (only when `length > 0`).
- `$ctx` is **one object updated before each reducer call**. Storing it keeps a
  reference that later shows the last reduced rule. Copy the integers.

## Building a typed AST

The usual shape: one node class per construct, reducers on rules that mean
something, and a left fold for operator chains (`X (op X)*` - the standard
replacement for left recursion).

```pp3
%skip  T_WHITESPACE  \s++
%token T_NUMBER      \d++
%token T_PLUS        \+
%token T_MINUS       \-

%pragma root Expression

Expression -> {
    $node = \array_shift($children);

    while ($children !== []) {
        $operator = \array_shift($children);
        $node = new \Binary($operator->value, $node, \array_shift($children));
    }

    return $node;
}
  : Number() ((<T_PLUS> | <T_MINUS>) Number())*
  ;

Number -> { return new \Num($offset, (int) $children->value); }
  : <T_NUMBER>
  ;
```

```php
final class Num { public function __construct(public readonly int $offset, public readonly int $value) {} }
final class Binary { public function __construct(public readonly string $op, public readonly object $left, public readonly object $right) {} }

$parser = (new \Phplrt\Compiler\Compiler())          // dev-time; ship a generated class
    ->load(\Phplrt\Source\FileSource::createFromPathname(__DIR__ . '/ast.pp3'))
    ->getParser();

$ast = $parser->parse(\Phplrt\Source\StringSource::createFromString('1 + 2 - 30'));
// Binary('-', Binary('+', Num(1@0), Num(2@4)), Num(30@8))
```

Notes on this example:

- `Expression` is a concatenation, so `$children` is **always** a list:
  `[Num]` for `7`, `[Num, Token(+), Num, Token(-), Num]` for `1 + 2 - 30`. No
  `is_array()` guard is needed.
- The operator tokens are kept (`<T_PLUS>`) because the fold needs them; the
  operands are already `Num` objects, so nothing is spliced apart.
- Class names in a `.pp3` reducer are fully qualified: the grammar has no `use`
  statements (see `pp3-grammar` / `phplrt-compiler` for class imports).
- Store the offset (and length if useful) on every node: later stages
  (type checks, evaluation) need it to report errors at the right place
  (`phplrt-error-reporting`).

## Tokens a reducer sees

`$children` for a token is a `Phplrt\Contracts\Lexer\TokenInterface`:
`id`, `name` (may be `null`), `value`, `offset`, `size`, `channel`, and
`captures` for regex groups. Compare by `id` (generated classes expose `T_*`
constants), not by name. A token from a nested lexer is a `TokenEmbedding`
with `children`. Details: `phplrt-lexer`.

## Common mistakes

| Symptom | Cause | Fix |
|---|---|---|
| Parent gets `['a','b','c']` instead of `[['a','b'],'c']` | nested sequence returned a bare array | return an object or `[$children]` |
| `TypeError` "must be of type array" in a reducer | reducer typed `array` on an alternation/optional/token rule | type it `mixed` or by the node class |
| Optional field is `[]` in the node | absent optional | `$x === [] ? null : $x` |
| Every node has the same position | `$ctx` stored in nodes | store `$ctx->begin` |
| Reducer "did nothing" | it returned `null` | return the value explicitly |
| Comma tokens in the list | token kept | `::T_COMMA::` / `->skip()` |
| Reducer never runs | the branch never wins, or `analyze(..., Mode::SyntaxCheck)` | check the alternative order; a rule with a reducer is never optimized away |
