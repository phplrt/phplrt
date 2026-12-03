# The runtime grammar

Reference for the `phplrt-parser` skill: the rule objects a `Parser` runs,
building one by hand, and the reading semantics every grammar inherits.
You rarely write these arrays yourself - `phplrt-parser-builder` and the pp3
compiler (`phplrt-compiler`) produce them - but you meet them in generated
classes and when debugging.

## Rule objects (`Phplrt\Parser\Grammar\*`)

A grammar is a `list<RuleInterface>`; rules refer to each other by **index**.

| Class | Constructor | Reads | Value for reducers | pp3 |
|---|---|---|---|---|
| `Lexeme` | `(int $tokenId, bool $keep = true)` | one token with that id | the token (nothing if `keep: false`) | `<T_X>` / `::T_X::` |
| `Concatenation` | `(list<int> $ruleIds)` | all rules in order | flat list | `a b c` |
| `Alternation` | `(list<int> $ruleIds)` | the first rule that matches | that rule's value | `a \| b` |
| `Optional` | `(int $ruleId)` | the rule or nothing | its value or `[]` | `a?` |
| `Repetition` | `(int $ruleId, int $min = 0, int\|float $max = INF)` | the rule, greedily, `min..max` times | flat list | `a*`, `a+`, `a{2,5}` |
| `Predicate` | `(int $ruleId, bool $isExpected = true)` | nothing; checks that the rule does (`&a`) / does not (`!a`) match here | nothing | `&a`, `!a` |
| `Adjacency` | `(bool $isExpected = true)` | nothing; checks the previous token ends exactly where the next begins | nothing | `~` |

Interfaces group them: `TerminalInterface` (`Lexeme`, `Adjacency`),
`ProductionInterface` (the rest), and `SequenceInterface`
(`Concatenation`, `Repetition` - the two whose value is a list).

- `tokenId` is the lexer's token id (position of the definition), not its
  name. Generated classes have `T_*` constants for them.
- `Repetition` stops as soon as an iteration reads nothing, so `(a?)*` does not
  loop forever.
- `Predicate` and `Adjacency` consume no tokens and add nothing to the result.

## Building a `Parser` by hand

```php
use Phplrt\Lexer\Builder\LexerBuilder;
use Phplrt\Parser\Context;
use Phplrt\Parser\Grammar\Concatenation;
use Phplrt\Parser\Grammar\Lexeme;
use Phplrt\Parser\Grammar\Repetition;
use Phplrt\Parser\Parser;
use Phplrt\Source\StringSource;

$lexer = new LexerBuilder();
$lexer->addPattern('\d++', 'T_DIGIT');   // token id 0
$lexer->addValue('+', 'T_PLUS');         // token id 1
$lexer->addPattern('\s++')->hide();

// Sum : <T_DIGIT> (::T_PLUS:: <T_DIGIT>)*
$parser = new Parser(
    lexer: $lexer->build()->toLexer(),
    grammar: [
        0 => new Concatenation([1, 2]),
        1 => new Lexeme(tokenId: 0),
        2 => new Repetition(ruleId: 3),
        3 => new Concatenation([4, 1]),
        4 => new Lexeme(tokenId: 1, keep: false),
    ],
    initial: 0,
    reducers: [
        0 => static fn(Context $ctx, array $children): int => \array_sum(
            \array_map(static fn($token): int => (int) $token->value, $children),
        ),
    ],
);

echo $parser->parse(StringSource::createFromString('1 + 2 + 3'));   // 6
$parser->withInitial(1)->parse(StringSource::createFromString('7')); // the T_DIGIT token

try {
    $parser->parse(StringSource::createFromString('1 +'));
} catch (\Phplrt\Parser\Exception\UnexpectedTokenException $e) {
    echo $e->getMessage();   // Syntax error, unexpected end of input  (no expectations table)
}
```

Constructor arguments (all named; only the first three are required):

| Argument | Meaning |
|---|---|
| `lexer` | any `LexerInterface` (`phplrt-lexer`) |
| `grammar` | `list<RuleInterface>` |
| `initial` | id of the start rule |
| `reducers` | `array<int, callable(Context, mixed): mixed>` by rule id |
| `expectations` | `array<int, string>` token id => name used in "X expected"; without it messages list nothing |
| `messages` | `array<int, string>` rule id => custom error message (placeholders allowed) |
| `kept`, `startPrediction`, `choicePrediction`, `sequencePrediction` | tables computed by the builder; see below |

The prediction tables and `kept` are **optimizations computed by the builder**.
Leave them empty when writing a grammar by hand: the parser then treats every
rule as kept and tries every rule, reading exactly the same sources, only
slower and reporting failures deeper in the rules. Never write them by hand -
a wrong table silently changes what the grammar accepts. (`lookahead` is an
older name of `startPrediction`; do not use it.)

The class is immutable once built; `withInitial()` returns a clone.

## Reading semantics (PEG)

phplrt reads a **PEG**: top-down, ordered choice, backtracking on failure, no
memoization, and the whole source must be consumed by `parse()`. Results below
were run through the builder:

| Grammar (pp3 notation) | Input | Result |
|---|---|---|
| `"a" \| "a" "b"` | `a b` | error: `unexpected "b"` - the first alternative already won |
| `"a" "b" \| "a"` | `a b` | `["a","b"]` - put the longer alternative first |
| `"a"* "a"` | `a a` | error: `unexpected end of input, T_A expected` - the repetition ate both |
| `"a"* \| "b"` | `b` | error: the empty repetition matched first, `b` is left over |
| `"a"* \| "b"` | (empty) | `[]` |

Practical rules:

- Order alternatives longest/most specific first; a nullable alternative goes
  last.
- A repetition or optional never gives back what it read to let a later rule
  match. Restructure (`a+` instead of `a* a`), or stop the loop with a
  negative predicate on what must stay for the rule after it.
- Left recursion (`Expr : Expr "+" Num`) never terminates and is rejected when
  the grammar is built. Use `Num ("+" Num)*` and fold in the reducer.
- Because failures backtrack, the reported error is the **furthest** position
  any attempt reached.

### Predicates and adjacency in practice

```pp3
%token T_NAME  [a-z]++
%token T_NS    \\
%token T_OPEN  \(
%token T_CLOSE \)
%skip  T_WS    \s++

%pragma root Expression

Qualified : (<T_NAME> ~ ::T_NS:: ~)* <T_NAME> ;   // a\b\c, but not "a \ b"
Constant  : Qualified() !::T_OPEN:: ;              // not followed by "("
Call      : Qualified() ::T_OPEN:: ::T_CLOSE:: ;
Expression: Constant() | Call() ;
```

Verified behaviour: `a\b\c` → `["a","b","c"]` via `Constant`, `a\b()` →
`["a","b"]` via `Call` (the predicate rejects the first alternative and the
parser backtracks into the second), `a \ b` →
`Syntax error, unexpected "\" (T_NS)`.

Adjacency compares positions in the **source**, so a skipped whitespace token
and a token on another channel both count as "something in between". It needs
a token before it in the same sequence - which is why the separator group
above is written `(<T_NAME> ~ "\" ~)*` and not `<T_NAME> (~ "\" ~ <T_NAME>)*`
(see `phplrt-parser-builder` for the build-time checks).

### Channels

Which tokens reach the grammar is decided by the lexer (`phplrt-lexer`):

- **Hidden** tokens (`%skip`, `->hide()`) never reach the parser at all.
- Tokens on a **user-defined channel** (e.g. comments, doc blocks) are stepped
  over wherever the grammar does not ask for them, and handed to a rule that
  references them by name. With `T_DOC` on its own channel and the grammar
  `<T_DOC>? <T_NUM> ::T_PLUS:: <T_NUM>`: `#doc\n1 + 2` gives
  `["#doc","1","2"]`, `1 #mid\n + 2 #tail` gives `["1","2"]`.
- Such tokens at the end of the source do not count as unread input.

## What the generated class looks like

A class from `phplrt-compiler` contains exactly this: `T_*` and kept-rule
constants, the tables as private constants, a constructor that builds the
lexer and `new \Phplrt\Parser\Parser(lexer: ..., grammar: [...], initial: ...,
reducers: [...], ...)` into `protected $parser`, `parse()` delegating to it,
and one `private static function reduce<Rule>(Context $ctx, mixed $children)`
per reducer. Reading it is the fastest way to see what the optimizer did to a
grammar.
