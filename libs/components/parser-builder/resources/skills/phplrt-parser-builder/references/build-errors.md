# Build-time errors of `ParserBuilder`

Reference for the `phplrt-parser-builder` skill. Every message below was
produced by `ParserBuilder::build()` (or `toParser()` where noted) on PHP 8.4.
The pp3 compiler runs the same passes, so a `.pp3` grammar reports the same
texts, with the snippet pointing into the grammar file.

## Exception types

- `Phplrt\Parser\Builder\Exception\ParserCompilerException` - base class of
  everything `build()` throws. `->context` is a `SourceReference` (source,
  offset, length) when the rule came from a grammar file, `null` for rules built
  in PHP. Any unexpected `\Throwable` inside a pass is wrapped as
  `An internal error occurs while compiling the parser: ...`.
- `CompilationFailedException extends ParserCompilerException` - a grammar
  error about one rule; `->definition` is the offending `RuleDefinition`.

Not wrapped: a `TypeError` from passing a non-`RuleDefinition` (for example a
token name string) inside the array of `addConcatenation()`/`addAlternation()`.

`(string) $e` renders a snippet. For rules built in PHP it points at the line
of the builder that threw, which is useless; print `getMessage()`.

## How rules are printed in messages

A rule is printed as `Name = body` when named, or as its body:
`<name is "T_NUM">` (token by name), `<id is 3>` (token by id),
`</\d++/ (T_DIGIT)>` (token by definition), `a b` (concatenation),
`a | b` (alternation), `a?`, `a*`, `a+`, `a{2,5}`, `&a` / `!a`, `~` / `!~`.
A nested anonymous production is shortened to `(...)`. Naming rules makes the
messages readable.

## The errors

### Wrong start: empty grammar

```text
The grammar of the parser contains no rules
```

Nothing was added to the builder.

### Left recursion

```text
Rule Expr = (...) | <name is "T_NUM"> is left recursive: Expr -> (...) -> Expr
Rule Expr = (...) Expr <name is "T_NUM"> is left recursive: Expr -> Expr
```

A rule can reach itself without consuming a token. The second case is
`Expr : "+"? Expr T_NUM` - the optional in front can match nothing, so it does
not protect the recursion. Fix by turning the recursion into a repetition:

```text
Expr : Expr "+" Num | Num        =>   Expr : Num ("+" Num)*
```

and fold the flat list in the reducer (see `phplrt-parser`). Right recursion
(`Expr : Num ("+" Expr)?`) is accepted but nests to the right; repetition is
usually what you want.

### Tokens

```text
Rule <name is "T_MINUS"> refers to the token, which is not recognized by the lexer
Rule <name is "T_WS"> refers to the hidden token /\s++/ (T_WS), which does not reach the parser
```

- Unknown: a typo, a token of another `LexerBuilder`, or a token id that does
  not exist. Referencing the `TokenDefinition` object returned by
  `addPattern()`/`addValue()` avoids typos.
- Hidden: `->hide()` removes the token from the stream entirely. To let some
  rules read it while others ignore it, put it on a channel instead
  (`phplrt-lexer-builder`); the parser steps over channel tokens wherever the
  grammar does not ask for them.

### References

```text
Rule Root = <name is "T_NUM"> Missing refers to the rule named "Missing", which has not been defined
Rule <name is "T_NUM"> A refers to itself through a chain of references
```

The second one is a reference that resolves to another reference that leads
back to it (`A -> B -> A`) without any real rule in between.

### Names

```text
Rule name of X = <name is "T_PLUS"> is not unique
```

Names become class constants of a generated parser, so they must be unique
among the rules that survive. Use `setAnonymous()` on helpers.

### Productions

```text
Rule Root = () must refer to at least one rule
Rule <name is "T_NUM">{3,1} cannot be repeated from 3 to 1 times
Rule !<name is "T_OPEN"> only looks at what comes next, so it builds nothing to reduce
```

- Empty concatenation/alternation: usually a container created for recursion
  (`addAlternation([], 'Value')`) whose `setRules()` was never called.
- `min > max`: almost always `addRepetition($rule, 3)` meaning "at least 3" -
  the second positional argument is **`$max`**. Use `min: 3`.
- A predicate has no value; put the reducer on the rule around it.

### Adjacency (`~`)

```text
Rule ~ describes a pair of tokens, so it cannot be a rule of its own
Rule ~ describes a pair of tokens, so it may only be written after a statement of a sequence, and (...) is not one
Rule ~ compares the token behind it, so it cannot open the sequence (...): the token it would compare belongs to whatever stands before the rule
Rule ~ compares the token behind it, but (...) of the sequence (...) may be recognized without reading one, so there may be no such token in the sequence at all. Write an alternative per case instead, so that every case names the tokens it compares
```

Adjacency checks that the token **before** it (in the same concatenation) ends
where the next token begins. Therefore:

- it must be an element of a concatenation, not an alternative, not the
  initial rule;
- something before it in that concatenation must read a token - it cannot be
  the first element, and the element right before it cannot be nullable
  (optional, `min: 0` repetition);
- it may be the **last** element: then it constrains the next token after the
  sequence, which is how "each repetition turn is glued to the next" is said.

Rewrite `T_NAME (~ "\" ~ T_NAME)*` (adjacency opens the repeated sequence) as
`(T_NAME ~ "\" ~)* T_NAME`.

### Messages (`setMessage()`)

```text
Rule <name is "T_PLUS">? can never report the message it carries: the rule is recognized even when the input does not match it
Rule <name is "T_OPEN"> can never report the message it carries: the rule containing it is rejected by this very token before it is entered
Rule <name is "T_PLUS"> can never report the message it carries: nothing reports the failure of a rule written in this place
```

A message fires only when a rule was **entered** and then failed. It is
rejected when:

- the rule always matches (optional, repetition with `min: 0`);
- it is a token that is the first element of a sequence, or an alternative of
  an alternation (the prediction table rejects the whole rule on that token,
  so the token itself never fails);
- it is inside a repetition (a failed iteration just ends the loop) or inside
  a predicate (a predicate swallows failures).

Put the message on an element **after** the token that commits the rule. For
`Call : T_NAME "(" Args ")"`, a message on `T_NAME` never fires (it is the
first token), while one on the `")"` reference fires for `f(1`:

```php
use Phplrt\Lexer\Builder\LexerBuilder;
use Phplrt\Parser\Builder\ParserBuilder;
use Phplrt\Parser\Exception\UnexpectedTokenException;
use Phplrt\Source\StringSource;

$lexer = new LexerBuilder();
$name = $lexer->addPattern('[a-z]++', 'T_NAME');
$num = $lexer->addPattern('\d++', 'T_NUM');
$open = $lexer->addValue('(', 'T_OPEN');
$close = $lexer->addValue(')', 'T_CLOSE');
$lexer->addPattern('\s++')->hide();

$g = new ParserBuilder();
$g->setInitialRule($g->addConcatenation([
    $g->addTokenReference($name),
    $g->addTokenReference($open)->skip(),
    $g->addRepetition($g->addTokenReference($num)),
    $g->addTokenReference($close)->skip()->setMessage('")" expected, got {token}'),
], 'Call'));

$r = $lexer->build();
try {
    $g->build($r)->toParser($r->toLexer())->parse(StringSource::createFromString('f(1'));
} catch (UnexpectedTokenException $e) {
    echo $e->getMessage();   // ")" expected, got end of input
}
```

The pp3 spelling is `@error("...")` after the element (`pp3-grammar`). Messages on the initial rule and on
entry points are always accepted. The optimizer runs before this check, so a
nested concatenation joined into its parent changes what counts as "first".

### Reducer code (at `toParser()`)

```text
The reducer of the rule Num cannot be compiled: syntax error, unexpected token ";"
```

A `PhpCodeReducer` is compiled with `eval()` when the parser is created, not
when the grammar is built. The rule is named by its rule name, or `#<id>`.

### Not an error, but surprising

| Situation | What happens |
|---|---|
| Rule not reachable from the initial rule or an entry point | dropped silently (logged at `info`), even if it is invalid |
| Identical alternative repeated (`a \| b \| a`) | the later copy is dropped (logged) |
| No `setInitialRule()` | the first rule added starts the grammar - usually a leaf token |
| An alternative that can never win (`a \| a b`) | accepted; PEG semantics, see `phplrt-parser` |
| Closure reducer + code generation | `UnsupportedReducerException` from `phplrt-compiler`; use `PhpCodeReducer` |
