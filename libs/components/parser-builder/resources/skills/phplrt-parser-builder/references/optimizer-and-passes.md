# Optimizer, entry points and passes

Reference for the `phplrt-parser-builder` skill. Checked against
`ParserBuilder`, the passes in `src/Compiler` and `src/Analysis`, and the
builder tests.

## The pipeline of `build()`

1. **Copy** the definitions (the builder's own objects are never modified, so
   `build()` is repeatable).
2. **Compiler passes**, by priority (passes of one priority run in
   registration order):

   | Priority constant | Purpose | Built-in behaviour |
   |---|---|---|
   | `ParserBuilder::PASS_PRIORITY_NORMALIZE` (0) | canonical shape | pick the initial rule, check name uniqueness, resolve `RuleReference`s, drop unreachable rules |
   | `PASS_PRIORITY_CHECK` (100) | reject invalid grammars | token references, empty productions / bad repetitions / predicate reducers, adjacency placement, left recursion |
   | `PASS_PRIORITY_OPTIMIZE` (200) | rewrite, same meaning | inline redundant single-child productions, join nested concatenations and nested repetitions, turn a `min: 0` repetition inside a sequence into an optional `min: 1` one, merge identical rules, drop repeated alternatives |
   | `PASS_PRIORITY_CHECK_AFTER_OPTIMIZE` (300) | catch what rewrites broke | messages that can never be reported |

3. **Assign ids** and produce the flat `Grammar\*` array.
4. **Analysis passes** compute the tables the runtime reads instead of
   re-deriving them: start prediction (which tokens can begin each rule), the
   kept-rule table (which rules produce a node), choice prediction (which
   alternatives are worth trying for a token) and sequence prediction (optional
   elements read in place).

Errors from any pass are `ParserCompilerException`s (see
[build-errors.md](build-errors.md)).

## What the optimizer changes - and what it never changes

Never changed: the set of accepted sources, the values reducers receive, the
error messages you attached.

Changed:

- **Rule count and ids.** Ids of the compiled grammar are assigned after the
  rewrites and do not follow the order you added rules; read them from
  `$result->constants`, never hard-code them.
- **Named rules without a reducer can vanish** - inlined into their parent or
  merged with an identical rule. Only surviving named rules appear in
  `ParserBuilderResult::$constants`.
- **Unreachable rules are removed** together with any errors they contain.

Seen through a logger (the logger example below), for

```text
Root : Plain() Kept() ;   Plain : <T_A> ;   #Kept : <T_B> ;   Dead : <T_B> ;  (unreachable)
```

```text
Building a parser out of 6 rule(s)
Rule Dead = <name is "T_B"> is removed, since the analysis cannot reach it
UnreachableRuleParserCompilerPass has left 5 rule(s) of 6
Rule Plain = <name is "T_A"> is replaced by <name is "T_A">, since it recognizes the very same input
RedundantProductionParserCompilerPass has left 4 rule(s) of 5
1 rule(s) are kept out of the optimization: Kept
Start prediction is known for 4 rule(s), 0 of them read an empty input
2 rule(s) of 4 are kept in the resulting tree
Choice prediction is known for 0 alternation(s)
0 element(s) of 0 sequence(s) are read in place
The parser of 4 rule(s) has been built
```

and `$result->constants` is `['Root' => 0, 'Kept' => 2]` - `Plain` is gone.

## Entry points

`$rule->setEntrypoint()` marks a named rule as a place parsing may start:

- it is never inlined, merged or dropped as unreachable;
- it always gets an id in `$result->constants` (and a class constant when the
  grammar is generated);
- a message on it is always reportable.

The initial rule is an entry point implicitly. Use entry points for every rule
you start with `Parser::withInitial($result->constants['Name'])`, and for rules
whose id you want stable across grammar edits. The pp3 spelling is `#Name`.

A rule with a reducer is also never inlined (its node must exist), and a rule
with a reducer or a message is never merged with an identical one.

## `ParserBuilderResult`

`build()` returns plain data, the same data a generated class carries:

| Property | Content |
|---|---|
| `grammar` | `list<Phplrt\Parser\Grammar\RuleInterface>` |
| `initial` | id of the start rule |
| `reducers` | `array<int, ReducerInterface>` (`CallableReducer` / `PhpCodeReducer`) |
| `constants` | `array<string, int>` - surviving named rules |
| `entrypoints` | `array<string, int>` - rules marked `setEntrypoint()` |
| `expectations` | `array<int, string>` - how each token is named in "X expected" |
| `messages` | `array<int, string>` - custom error messages by rule id |
| `kept`, `startPrediction`, `choicePrediction`, `sequencePrediction` | runtime tables |

`toParser(LexerInterface $lexer)` turns it into a `Phplrt\Parser\Parser`
(compiling `PhpCodeReducer`s with `eval()`). To write it into a class, wrap it
with the lexer result in `Phplrt\Compiler\CompilerResult` and use
`GeneratedOutput` (`phplrt-compiler`; reducers must all be `PhpCodeReducer`).

## Logging

`ParserBuilder` is `LoggerAwareInterface`. Passes log what they removed or
rewrote at `info`, and every pass run at `debug`. Messages use PSR-3
`{placeholder}`s:

```php
use Phplrt\Lexer\Builder\LexerBuilder;
use Phplrt\Parser\Builder\ParserBuilder;
use Psr\Log\AbstractLogger;

$lexer = new LexerBuilder();
$lexer->addValue('a', 'T_A');
$lexer->addValue('b', 'T_B');

$g = new ParserBuilder();
$g->setLogger(new class extends AbstractLogger {
    public function log($level, \Stringable|string $message, array $context = []): void
    {
        if ($level === 'info') {
            echo \strtr((string) $message, \array_combine(
                \array_map(static fn($k): string => '{' . $k . '}', \array_keys($context)),
                \array_map('strval', $context),
            )), "\n";
        }
    }
});

$g->setInitialRule($g->addConcatenation([
    $g->addConcatenation([$g->addTokenReference('T_A')], 'Plain'),       // no reducer: inlined
    $g->addConcatenation([$g->addTokenReference('T_B')], 'Kept')->setEntrypoint(),
], 'Root'));
$g->addTokenReference('T_B', 'Dead');                                     // unreachable

$result = $g->build($lexer->build());   // prints the log shown above
```

This is the quickest way to find out why a rule "disappeared" or why a grammar
is smaller than expected.

## Custom passes

```php
use Phplrt\Lexer\Builder\LexerBuilder;
use Phplrt\Lexer\Builder\LexerBuilderResult;
use Phplrt\Parser\Builder\Compiler\NestedConcatenationParserCompilerPass;
use Phplrt\Parser\Builder\Compiler\ParserBuildingContext;
use Phplrt\Parser\Builder\Compiler\ParserCompilerPassInterface;
use Phplrt\Parser\Builder\Exception\CompilationFailedException;
use Phplrt\Parser\Builder\ParserBuilder;

/** Rejects a named rule whose name is not PascalCase. */
final class PascalCaseRuleNamesPass implements ParserCompilerPassInterface
{
    public function process(ParserBuildingContext $context, LexerBuilderResult $lexer): void
    {
        foreach ($context->rules as $rule) {
            if ($rule->name !== null && !\preg_match('/^[A-Z][A-Za-z0-9]*$/', $rule->name)) {
                throw new CompilationFailedException($rule, \sprintf('Rule name "%s" is not PascalCase', $rule->name));
            }
        }
    }
}

$lexer = new LexerBuilder();
$lexer->addPattern('\d++', 'T_NUM');

$g = new ParserBuilder();
$g->setInitialRule($g->addTokenReference('T_NUM', 'number'));
$g->addCompilerPass(new PascalCaseRuleNamesPass(), ParserBuilder::PASS_PRIORITY_CHECK);
$g->removeCompilerPass(NestedConcatenationParserCompilerPass::class); // opt out of one rewrite

try {
    $g->build($lexer->build());
} catch (CompilationFailedException $e) {
    echo $e->getMessage();    // Rule name "number" is not PascalCase
}
```

- `ParserBuildingContext` exposes `rules` (the copied definitions, writable -
  a pass may rewrite them), `initial`, `logger`, `isEntrypoint($rule)` and
  `collectReachableRules()`. Walk children with `$rule->children` and rewrite
  them with `$rule->replaceChildren(fn($child) => ...)`.
- `addCompilerPass($pass, $priority = PASS_PRIORITY_CHECK)`; any integer works,
  the constants are the conventional slots.
- `removeCompilerPass(Class::class)` removes every instance of that class at
  any priority. Removing a *check* pass lets invalid grammars through to the
  runtime; removing an *optimization* only costs speed.
- `addAnalysisPass(ParserAnalysisPassInterface $pass)` adds a pass that reads
  the compiled grammar (`Analysis\ParserResultContext`: `grammar`, `initial`,
  `reducers`, `constants`, the tables) after ids are assigned.
- A `.pp3` grammar can register and disable passes through pragmas; see
  `pp3-grammar`.
