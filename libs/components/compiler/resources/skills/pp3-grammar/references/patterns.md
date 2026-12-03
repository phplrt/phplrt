# Grammar patterns

Idioms that recur in every grammar, each verified against the compiler. Larger
real grammars: the PP3 grammar itself
(`libs/components/compiler/resources/pp3.pp3` in the phplrt repository) and
https://github.com/phplrt/grammars.

## Contents

- [Expression precedence](#expression-precedence)
- [Separated lists](#separated-lists)
- [Keywords vs identifiers](#keywords-vs-identifiers)
- [Strings](#strings)
- [Comments](#comments)
- [Newline-terminated statements](#newline-terminated-statements)
- [Qualified names](#qualified-names)
- [Pairs into an associative array](#pairs-into-an-associative-array)
- [Docblocks attached to declarations](#docblocks-attached-to-declarations)
- [Deciding with lookahead](#deciding-with-lookahead)

## Expression precedence

One rule per precedence level, **loosest first**; each level is written in
terms of the next tighter one. Left recursion is not allowed, so binary
operators are a repetition folded left in the reducer; right-associative ones
recurse on the right.

```pp3
%skip  T_WHITESPACE  \s++

%token T_NUMBER      \d++(?:\.\d++)?
%token T_POW         \*\*
%token T_MUL         \*
%token T_DIV         /
%token T_PLUS        \+
%token T_MINUS       -
%token T_LP          \(
%token T_RP          \)

%pragma root Expression

// Left-associative: fold the flat list [operand, operator, operand, ...]
Expression -> {
    $result = \array_shift($children);

    while ($children !== []) {
        $operator = \array_shift($children);
        $operand = \array_shift($children);

        $result = $operator->value === '+' ? $result + $operand : $result - $operand;
    }

    return $result;
}
  : Term() ((<T_PLUS> | <T_MINUS>) Term())*
  ;

Term -> {
    $result = \array_shift($children);

    while ($children !== []) {
        $operator = \array_shift($children);
        $operand = \array_shift($children);

        $result = $operator->value === '*' ? $result * $operand : $result / $operand;
    }

    return $result;
}
  : Unary() ((<T_MUL> | <T_DIV>) Unary())*
  ;

// Prefix operators sit above the level they apply to: -2 ** 2 is -(2 ** 2)
Unary
  : Negation()
  | Power()
  ;

Negation -> { return -$children[0]; }
  : ::T_MINUS:: Unary()
  ;

// Right-associative: recurse on the right-hand side instead of repeating
Power -> { return isset($children[1]) ? $children[0] ** $children[1] : $children[0]; }
  : Primary() (::T_POW:: Unary())?
  ;

Primary
  : Number()
  | Group()
  ;

// Without a reducer a group would hand over [value], an array of one
Group -> { return $children[0]; }
  : ::T_LP:: Expression() ::T_RP::
  ;

Number -> { return (float) $children->value; }
  : <T_NUMBER>
  ;
```

Results: `1 + 2 * 3` = 7, `10 - 4 - 3` = 3, `2 ** 3 ** 2` = 512,
`-2 ** 2` = -4, `2 ** -1` = 0.5, `(1 + 2) * -3` = -9.

Why it is written this way:

- **Operators are kept** (`<T_PLUS>`) where the reducer must tell them apart,
  discarded (`::T_POW::`) where the level has one operator.
- **The fold reducers work for a single operand too**: `Term()` alone gives
  `[value]`, the loop does not run.
- **Every alternative of a choice has its own rule with a reducer** (`Negation`,
  `Group`), so the choices `Unary` and `Primary` always pass one value up.
  Writing `Unary : <T_MINUS> Unary() | Primary()` instead makes `$children`
  an array for one alternative and a value for the other.
- For an AST instead of a value, build `new \App\Ast\Binary($op, $left,
  $right)` in the fold; keep `$operator->offset` for error positions.
- Many levels with identical shape: one rule per level is still the clearest;
  share the fold by calling a helper in a generated parser subclass
  (`return $this->foldLeft($children);`, see [reducers.md](reducers.md#class-names-this-generated-code)).
- Comparison operators that must not chain (`a < b < c`): use `?` instead of
  `*` - `Comparison : Sum() (<T_CMP> Sum())? ;`.

## Separated lists

```pp3
// One or more, no trailing separator
Names : <T_NAME> (::T_COMMA:: <T_NAME>)* ;

// Zero or more, inside brackets
List : "[" (Value() ("," Value())*)? "]" ;

// Optional trailing comma: a failed turn of the repetition is rewound
Arguments : <T_NAME> (::T_COMMA:: <T_NAME>)* ::T_COMMA::? ;
```

- `(Value() ",")*` would demand a trailing comma; `Value() ("," Value())*` is
  the standard shape.
- The values arrive flat in the enclosing rule. A list that must stay one item
  in its parent needs a reducer returning an object (`\ArrayObject`, a node).
- `(Value() ","?)*` accepts `a b` without commas - usually a bug.

## Keywords vs identifiers

```pp3
%skip  T_WHITESPACE  \s++

// Keywords first, each closed by \b so "iffy" stays a name
%token T_IF          if\b
%token T_ELSE        else\b
%token T_NAME        [a-z_][a-z0-9_]*+
%token T_LP          \(
%token T_RP          \)
%token T_LB          \{
%token T_RB          \}
%token T_COMMA       ,

%pragma root Statements

Statements : Statement()* ;

Statement
  : If()
  | Call()
  ;

If : ::T_IF:: ::T_LP:: <T_NAME> ::T_RP:: Block() (::T_ELSE:: Block())? ;

Block : ::T_LB:: Statements() ::T_RB:: ;

Call : <T_NAME> ::T_LP:: Arguments()? ::T_RP:: ;

Arguments : <T_NAME> (::T_COMMA:: <T_NAME>)* ::T_COMMA::? ;
```

`if (x) { iffy(a, b,) } else { f() }` parses; `iffy` is a `T_NAME`.

- Named keyword tokens above `T_NAME`; never inline `"if"` (it would land after
  `T_NAME` and never match, or clash with a declared `T_IF`).
- Contextual keywords (a keyword that is also a valid name somewhere): accept
  both where names are allowed - `Identifier : <T_NAME> | <T_IF> | <T_ELSE> ;`.
- Identifier syntax with `-` or Unicode: a `KEYWORD_END` fragment
  ([tokens-and-lexer.md](tokens-and-lexer.md#keywords-and-identifiers)).

## Strings

**One token** when the string has no inner structure - an unterminated string
is then simply an unknown token:

```pp3
%token T_STRING  "((?:[^"\\]|\\.)*+)"
```

`$children->captures[0]` is the body; unescape with `\stripcslashes()` or a
`match` over escapes.

**A state** when the inside has its own tokens (escapes you want to see,
interpolation):

```pp3
%skip  T_WHITESPACE   \s++

%token        T_QUOTE_OPEN   "        -> state(string)
%token string:T_ESCAPE       \\.
%token string:T_TEXT         [^"\\]++
%token string:T_QUOTE_CLOSE  "        -> exit()

%pragma root Strings

Strings : String()* ;

String -> {
    $parts = $children->children;
    $last = $parts[\count($parts) - 1] ?? null;

    // The inner lexer may stop at the end of input without reading the exit token
    if ($last?->name !== 'T_QUOTE_CLOSE') {
        throw \Phplrt\Parser\Exception\UnexpectedTokenException::becauseUnexpectedTokenProduced($source, $children);
    }

    $result = '';

    foreach ($parts as $part) {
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

Nested interpolation (`"a ${ "b ${ c }" }"`) cannot be expressed with states,
which nest one level; it needs a `%lexer` (`phplrt-lexer`).

## Comments

```pp3
%skip  T_LINE_COMMENT   //[^\n]*+
%skip  T_BLOCK_COMMENT  /\*.*?\*/
```

- `.` matches newlines by default, so the lazy `.*?` spans lines and stops at
  the first `*/`.
- `#` comments: `\#[^\n]*+` (the backslash is optional without the `x` flag).
- Nested block comments need a `%lexer` counting depth.
- Comments some rules must read (docblocks): a channel, below.

## Newline-terminated statements

Skip only horizontal whitespace and make the line break a token:

```pp3
// Newlines end a command; blank lines and comments are allowed
%skip  T_SPACE    \h++
%skip  T_COMMENT  \#[^\n]*+
%token T_EOL      \R
%token T_WORD     [^\s\#]++

%pragma root Script

Script : ::T_EOL::* (Command() (::T_EOL::+ Command())* ::T_EOL::*)? ;

Command -> { return \implode(' ', \array_map(static fn($word) => $word->value, $children)); }
  : <T_WORD>+
  ;
```

Leading, trailing and repeated blank lines are accepted; an empty input gives
`[]`.

## Qualified names

When the name is regular, let the lexer do it - longest spelling first:

```pp3
%token T_NAME_FULLY_QUALIFIED  (\\\w++)++
%token T_NAME_QUALIFIED        \w++(\\\w++)++
%token T_NAME                  \w++
```

When parts must be separate tokens (whitespace forbidden between them but
allowed elsewhere), use adjacency `~`
([rules-and-semantics.md](rules-and-semantics.md#adjacency--and-)).

## Pairs into an associative array

A pair rule **without** a reducer flattens into its parent, which reads it two
at a time - the trick JSON objects use:

```pp3
%skip  T_WHITESPACE  \s++
%token T_STRING      "((?:[^"\\]|\\.)*+)"
%token T_NUMBER      -?\d++

%pragma root Object

Object -> {
    $result = [];

    for ($i = 0; isset($children[$i]); $i += 2) {
        $result[$children[$i]->captures[0]] = (int) $children[$i + 1]->value;
    }

    return new \ArrayObject($result);
}
  : "{" (Member() ("," Member())*)? "}"
  ;

Member : <T_STRING> ":" <T_NUMBER> ;
```

`{"a": 1, "b": 2}` gives `ArrayObject(['a' => 1, 'b' => 2])` - an object, so
the map survives being nested in another rule. Return a plain array only from
the root.

## Docblocks attached to declarations

```pp3
%skip  T_WHITESPACE   \s++
%token T_DOC_COMMENT  /\*\*.*?\*/  -> channel(docblocks)
%token T_NAME         [a-z]++

%pragma root Declarations

Declarations : Declaration()* ;

Declaration -> {
    $name = \array_pop($children);
    $doc = $children[0] ?? null;

    return $name->value . ' <- ' . ($doc?->value ?? 'no docblock');
}
  : <T_DOC_COMMENT>? <T_NAME>
  ;
```

The parser steps over channel tokens wherever a rule does not ask for them, so
docblocks elsewhere (between expressions, at the end of the file) are ignored.

## Deciding with lookahead

```pp3
// a name that is not a call
Variable : <T_NAME> !::T_LP:: ;

// read statements up to "end" without consuming it
Body : (!::T_END:: Statement())* ;

// try the expensive rule only after a cheap check
Closure : &::T_FN:: FunctionLiteral() ;
```

Prefer ordering alternatives (`Call() | Variable()`) when that alone is
enough; use a predicate when the decision would otherwise consume input that
another rule needs.
