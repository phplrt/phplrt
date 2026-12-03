# Reducers in a grammar

A reducer is PHP code attached to a rule; whatever it returns becomes the
rule's value for the rule above. The runtime contract behind it (`Context`,
how values are passed around) is `phplrt-parser`; how reducers end up in the
generated class is `phplrt-compiler`.

## Contents

- [Syntax](#syntax)
- [The shape of `$children`](#the-shape-of-children)
- [Flattening](#flattening)
- [Return values](#return-values)
- [Variables](#variables)
- [Tokens](#tokens)
- [Tokens from a nested lexer](#tokens-from-a-nested-lexer)
- [Building an AST](#building-an-ast)
- [Class names, `$this`, generated code](#class-names-this-generated-code)
- [Errors from a reducer](#errors-from-a-reducer)

## Syntax

```pp3
Number -> { return (int) $children->value; }
  : <T_DIGIT>
  ;
```

- `-> { ... }` sits between the rule name (and its `@error`, if any) and `:`.
- The block is a PHP **function body**: statements, `return`. It is read with
  PHP's own tokenizer, so braces inside strings and comments are safe.
- `-> {}` is the same as no reducer.
- No `-> \App\Node` class shorthand: a reducer is always a code block.

## The shape of `$children`

It depends on the **kind of rule body**, not on the input:

| Body                                         | `$children`                                          |
|----------------------------------------------|------------------------------------------------------|
| `<T_X>`                                      | the token                                            |
| `a \| b \| c`                                | exactly what the matched alternative produced        |
| `x?` (the whole body)                        | the value of `x`, or `[]` when absent                |
| sequence `a b c`                             | array of the values of its parts                     |
| repetition `x*`, `x+`, `x{n,m}`              | array (empty for zero turns)                         |
| a lone rule reference `Other()`              | array with one element (the value of `Other`)        |
| a lone discarded token `::T_X::`             | `[]`                                                 |

In a sequence, `::T_X::`, inline tokens, predicates and `~` contribute nothing;
an optional part that is absent contributes nothing, so indices shift:

```pp3
Declaration : <T_DOC_COMMENT>? <T_NAME> ;
// "/** x */ a" -> [doc, name]      "a" -> [name]
// read from the end: $name = \array_pop($children); $doc = $children[0] ?? null;
```

The choice row is the one that bites: an alternative that is a sequence hands
over an array, another alternative a single value.

```pp3
Unary -> { return \is_array($children) ? -$children[1] : $children; }   // ✘
  : <T_MINUS> Unary()
  | Primary()          // Primary may be "(" Expr() ")" -> also an array, [value]
  ;
```

Give each alternative a rule of its own with a reducer, and the choice just
passes through one value ([patterns.md](patterns.md#expression-precedence)).

## Flattening

A value that is a PHP **array** is spliced into the array of the enclosing
sequence/repetition instead of being nested - with its keys dropped:

```pp3
Root : <T_A> Pair() <T_B> ;
Pair : <T_DIGIT> <T_DIGIT> ;
// "a 1 2 b" -> Root gets [a, 1, 2, b], not [a, [1, 2], b]
```

This holds whether `Pair` has no reducer or a reducer returning an array
(`return ['k' => $v]` arrives as one more flat element `$v`). Use it on purpose
for pairs read in twos (a JSON object's `key, value, key, value`), avoid it
everywhere else by returning an object:

```pp3
Pair -> { return new \App\Ast\Pair($children[0], $children[1]); }
  : <T_DIGIT> <T_DIGIT>
  ;
```

Only the root's array reaches the caller as-is.

## Return values

- `null` means "no result": the rule's children pass up as if there were no
  reducer. A JSON-like `null` literal therefore needs a wrapper object.
- `false`, `0`, `''`, `[]` are real values (`[]` is flattened away like any
  array).
- Objects and scalars are passed up as one element.

## Variables

| Variable              | Value                                              |
|-----------------------|----------------------------------------------------|
| `$children`           | see above                                          |
| `$ctx`                | the `Phplrt\Parser\Context`                        |
| `$offset` / `$begin`  | byte offset where the rule starts                  |
| `$length`             | byte length of the rule                            |
| `$end`                | `$offset + $length`                                |
| `$source`             | the source being parsed (`ReadableInterface`)      |
| `$content`            | the whole source text                              |
| `$rule`               | the id of the rule being reduced                   |

The shorthands are declared only when the body uses them, so unused ones cost
nothing. Positions are bytes and cover only **kept** tokens: for
`"(" <T_DIGIT> ")"` on `( 42 )`, `$offset` is 2 and `$length` 2. A rule that
kept nothing has length 0 at the current position. Line/column from an offset:
`phplrt-position`.

## Tokens

The kept tokens in `$children` implement `Phplrt\Contracts\Lexer\TokenInterface`
(the runtime lexer produces `Phplrt\Lexer\Token\Token`):

- `->value` - the matched text; `->name` - e.g. `T_NAME`;
- `->id` - the numeric id; in hot code compare it against the generated
  `MyParser::T_X` constants rather than comparing names;
- `->offset`, `->size` - bytes;
- `->captures` (on `Token`, not on the interface) - capture groups of the pattern, numbered from 0 per token:
  `%token T_STRING "((?:[^"\\]|\\.)*+)"` -> `$children->captures[0]` is the
  body without quotes.

## Tokens from a nested lexer

A token with `-> state(x)` (or entering a `%lexer`) is a
`Phplrt\Lexer\Token\TokenEmbedding`: `->value` is only the opening text, `->size`
covers everything the inner lexer read, and `->children` (also iterable,
countable, `ArrayAccess`) lists the inner tokens - `%skip`ped ones excluded.

```pp3
String -> {
    $result = '';

    foreach ($children->children as $part) {
        $result .= match ($part->name) {
            'T_ESCAPE' => \substr($part->value, 1),
            'T_TEXT' => $part->value,
            default => '',
        };
    }

    return $result;
}
  : <T_QUOTE_OPEN>
  ;
```

Inner tokens are not visible to rules; parsing *structure* inside an embedding
means either a single grammar without states, or calling another parser from
the reducer.

## Building an AST

```pp3
%skip  T_WHITESPACE  \s++
%token T_NUMBER      \d++
%token T_NAME        [a-z_]\w*+

%pragma root Expression

Expression
  : Call()
  | Name()
  | Number()
  ;

// f(a, g(1), 2)
Call -> {
    $name = \array_shift($children);

    return new \App\Ast\Call($offset, $name->value, $children);
}
  : <T_NAME> "(" (Expression() ("," Expression())*)? ")"
  ;

Name -> { return new \App\Ast\Name($offset, $children->value); }
  : <T_NAME>
  ;

Number -> { return new \App\Ast\Number($offset, (int) $children->value); }
  : <T_NUMBER>
  ;
```

`f(a, g(1), 2)` gives `Call(f, [Name(a), Call(g, [Number(1)]), Number(2)])`.
Every child is an object, so the argument list arrives flat and intact after
the name. Guidelines:

- One node class per construct; nodes are plain value objects that receive
  only the values they need (keep `$offset` on each for later error messages).
- Rules without a reducer are fine as glue - their values flow into the parent.
- A rule whose value is a list should return a collection object, or be read
  flat by its parent; a bare array will be spliced.

## Class names, `$this`, generated code

- A grammar has no `use` statements. When loaded with `getParser()`, reducers
  are evaluated in the global namespace; in a generated class they live in its
  namespace. Write `\Fully\Qualified\Names`, or generate with class imports and
  never load that grammar in-memory (`phplrt-compiler`).
- Functions: write `\strlen`, `\array_map` - harmless and fast either way.
- `$this` is the parser object only in a **generated** parser (reducers become
  methods). A subclass can expose `protected` helpers the grammar calls
  (`return $this->number($children->value);`). With `getParser()` the same
  grammar fails with `Using $this when not in object context`.
- Reducer code is copied verbatim into the generated file. `getParser()`
  rejects a reducer with a PHP syntax error (`The reducer of the rule R cannot
  be compiled: ...`), but `phplrt compile` writes it out as is - load the
  generated class in a test.

## Errors from a reducer

Reducers run after the whole input has been recognized, bottom-up, and never
for an abandoned alternative. They cannot reject an alternative and make the
parser try another; grammar-level decisions belong in rules and predicates.
A reducer may throw to report a semantic error at a token:

```php
throw \Phplrt\Parser\Exception\UnexpectedTokenException::becauseUnexpectedTokenProduced($source, $children);
```

Richer diagnostics (custom exception classes, pointing at a node's offset,
printing with a source snippet): `phplrt-error-reporting`.
