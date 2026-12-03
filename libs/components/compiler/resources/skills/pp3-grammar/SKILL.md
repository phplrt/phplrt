---
name: pp3-grammar
description: Writes, reviews and debugs phplrt grammars in the PP3 language (.pp3 files) - %token/%skip/%fragment lexemes, lexer states and nested lexers (state/exit/channel actions, %lexer), rules with <T_X>, ::T_X::, Rule() and inline "..."/regex tokens, quantifiers, &/! predicates, ~/!~ adjacency, PHP reducers ($children, $offset), @error messages, %include and %pragma (root, PCRE flags, compiler passes). Covers PEG semantics (ordered choice, greedy repetition, no left recursion, whole input) and idioms - precedence ladders, separated lists, keywords vs identifiers, strings, comments. Use when creating or editing a .pp3 grammar, designing the tokens or rules of a phplrt parser, fixing a grammar that does not compile or parses the wrong thing, or decoding a PP3 compile error. Generating and shipping the parser is phplrt-compiler; legacy .pp2 syntax is pp2-grammar.
---

# PP3 grammar language

A `.pp3` file describes a language for phplrt: **tokens** (regular expressions the
lexer cuts the text into) and **rules** (the order the parser expects them in),
plus optional PHP **reducers** that turn what a rule matched into your value or
AST node. The compiler (`phplrt/compiler`, a dev dependency) reads the file and
either builds a parser in memory or generates a PHP class from it.

The parser is a **PEG** parser: alternatives are tried in order, the first that
matches wins, repetitions are greedy, left recursion is refused, and the whole
input has to be read. Most surprises come from this - read
[PEG semantics](#peg-semantics---the-four-rules) before writing rules.

## Which skill

| Task                                                     | Skill                    |
|----------------------------------------------------------|--------------------------|
| Write or fix the grammar itself                          | **this one**             |
| `phplrt check/compile`, generated class, CI, `--use`     | `phplrt-compiler`        |
| A `.pp2` grammar (`%token a b -> state`, `#Node`, `->`)  | `pp2-grammar`            |
| Running the lexer, tokens, `TokenEmbedding`, custom lexer| `phplrt-lexer`           |
| Same tokens declared from PHP (`LexerBuilder`)           | `phplrt-lexer-builder`   |
| Runtime parser, `Context`, `analyze()`, `withInitial()`  | `phplrt-parser`          |
| Same rules declared from PHP (`ParserBuilder`)           | `phplrt-parser-builder`  |
| Pretty syntax errors, reporting errors from reducers     | `phplrt-error-reporting` |

## Workflow

1. **Tokens first.** List every lexeme; put keywords and longer operators above
   the generic patterns that would swallow them. Skip whitespace/comments.
2. **Rules, without reducers.** Set `%pragma root`. With no reducers the parser
   returns the kept tokens, which is enough to check the shape.
3. **Check:** `vendor/bin/phplrt check grammar.pp3 -v` - exit 0 means it
   compiles. `Rules: Loaded N / After 1-2` for a big grammar means the root is
   wrong, not that the optimizer did well.
4. **Parse samples** - valid ones *and* broken ones (missing tokens, trailing
   junk, keywords used as names):

   ```php
   use Phplrt\Compiler\Compiler;
   use Phplrt\Source\FileSource;
   use Phplrt\Source\StringSource;

   $parser = (new Compiler())
       ->load(FileSource::createFromPathname(__DIR__ . '/grammar.pp3'))
       ->getParser();

   var_dump($parser->parse(StringSource::createFromString('2 + 3')));
   ```

5. **Add reducers** bottom-up, re-running the samples after each.
6. **Add `@error`** where the default "unexpected X, Y expected" is unhelpful.
7. **Generate** the parser class and commit it - see `phplrt-compiler`.
   `getParser()` is the dev loop, not production.

## A complete grammar

```pp3
// A config language: one "name = value" per line, "#" starts a comment
%skip  T_WHITESPACE  \s++
%skip  T_COMMENT     #[^\n]*+

// Keywords go before T_NAME, or T_NAME reads them first
%token T_TRUE        true\b
%token T_FALSE       false\b
%token T_NUMBER      -?\d++(?:\.\d++)?
%token T_STRING      "((?:[^"\\]|\\.)*+)"
%token T_NAME        [a-zA-Z_][a-zA-Z0-9_.]*+

%pragma root Config

// Pair has no reducer, so its values reach Config flattened:
// name, value, name, value, ...
Config -> {
    $result = [];

    for ($i = 0; isset($children[$i]); $i += 2) {
        $result[$children[$i]->value] = $children[$i + 1];
    }

    return $result;
}
  : Pair()*
  ;

Pair : <T_NAME> "=" @error("\"=\" is expected after a name, got {token}") Value() @error("a value is expected, got {token}") ;

Value
  : Boolean()
  | Number()
  | String()
  ;

Boolean -> { return $children->value === 'true'; }
  : <T_TRUE>
  | <T_FALSE>
  ;

Number -> { return 0 + $children->value; }
  : <T_NUMBER>
  ;

String -> { return \stripcslashes($children->captures[0]); }
  : <T_STRING>
  ;
```

`debug = true` / `cache.ttl = 3600` / `name = "x"` gives
`['debug' => true, 'cache.ttl' => 3600, 'name' => 'x']`; `name 42` fails with
`"=" is expected after a name, got "42" (T_NUMBER)`.

## Syntax at a glance

**Declarations** (each `%...` directive is one line):

| Written                               | Means                                                   |
|---------------------------------------|---------------------------------------------------------|
| `%token T_NAME  regex`                | a token the parser can read                             |
| `%skip  T_NAME  regex`                | read and dropped (whitespace, comments)                 |
| `%token state:T_NAME regex`           | a token of the lexer state `state`                      |
| `%token *:T_NAME regex`               | the token in every state (also with `%skip`)            |
| `%token T_X regex -> action(), ...`   | `state(x)`, `exit()`, `channel(x)` - not on `%skip`     |
| `%fragment NAME regex`                | a named regex piece, used as `(?&NAME)` in tokens       |
| `%lexer state -> { new \My\Lexer() }` | a hand-written `LexerInterface` reads that state        |
| `%include path/file`                  | read another grammar here (relative, `.pp3` optional)   |
| `%pragma root Rule`                   | where parsing starts (**always set it**)                |
| `%pragma lexer.pcre.flag i`           | PCRE flag on/off, passes - [details](references/includes-and-pragmas.md) |
| `Rule : body ;`                       | a rule (`;` optional); `#Rule` keeps it as an entry point |
| `Rule @error("...") -> { php } : body ;` | message and reducer, in this order                  |
| `// ...`, `/* ... */`                 | comments                                                |

**Rule body:**

| Written              | Means                                                            |
|----------------------|------------------------------------------------------------------|
| `<T_X>`              | read token, **keep** it in `$children`                           |
| `::T_X::`            | read token, **discard** it                                       |
| `Rule()`             | read another rule (parentheses are mandatory)                    |
| `"text"`, `/regex/`  | inline token, always discarded; `/\//` for a lone slash          |
| `a b`, `a \| b`, `( )` | sequence, ordered choice, group                                |
| `? * + {n} {n,m} {n,} {,m}` | quantifiers on a token, rule or group                     |
| `&e`, `!e`           | lookahead: go on only if `e` does / does not match; reads nothing |
| `a ~ b`, `a !~ b`    | nothing / something must stand between the two tokens in the source |
| `e @error("...")`    | message when `e` fails after the rule is entered                 |

## Tokens - the rules that bite

Full detail: [references/tokens-and-lexer.md](references/tokens-and-lexer.md).

- **One line, whitespace-separated: name, pattern, optional `-> actions`.** The
  pattern cannot contain a literal space (`[a-z ]` breaks the line) - write
  `\x20` or `\s`. No delimiters, no flags suffix.
- **First match wins, not longest.** The lexer is one PCRE alternation in
  declaration order: `**` before `*`, `<=` before `<`, keywords before `T_NAME`.
- **Close keywords:** `if\b` (or `if(?![\w-])` when names may contain `-`), else
  `iffy` lexes as `if` + `fy`.
- **Inline tokens are appended where their rule is declared**, after every
  `%token` above it. `"true"` written in a rule below `%token T_NAME [a-z]++`
  is never produced - `T_NAME` reads `true` first, silently. Declare keywords as
  named tokens. An inline token equal to a declared one (`"if"` vs `%token T_IF
  if`, `"("` vs `%token T_LP \(`) is a compile error - pick one style per
  piece of punctuation.
- **A token must never match the empty string** (`a*`): the lexer throws at
  runtime as soon as it is tried and nothing else matched first.
- `%skip` tokens never reach the parser and cannot be referenced or carry
  actions. To read comments only sometimes, put them on a `channel(x)`.
- PCRE flags default to `S u s m`: `.` matches newlines, `^`/`$` are per line.
- **States nest one level**: `state(x)` works from the initial state only and
  `exit()` returns there; nothing forces the `exit()` token before end of input.

## Rules - shape

Full detail: [references/rules-and-semantics.md](references/rules-and-semantics.md).

- Keep tokens that carry data (`<T_NAME>`), discard punctuation (`::T_COMMA::`,
  `","`).
- Rules may be declared in any order and in any included file.
- The first rule declared is the default root - which changes with include
  order. `%pragma root` once, in the main file.
- `#Rule` (kept) survives optimization, becomes a public constant of the
  generated parser and can be a start rule; mark only rules you start at.

## PEG semantics - the four rules

1. **Ordered choice, no second chance.** `Expr : Name() | Call() ;` reads `f` as
   a `Name`, the choice is done, and `f(a)` fails at `(`. Put the longer /
   more specific alternative first: `Call() | Name()`. A choice backtracks only
   while an alternative *fails*.
2. **Greedy repetition, no giving back.** `<T_N>* <T_N>` never matches: the star
   eats every `T_N`. Write `<T_N>+` or restructure. A failed *turn* of a
   repetition is rewound, so `<T_N> (::T_COMMA:: <T_N>)* ::T_COMMA::?` accepts
   a trailing comma.
3. **No left recursion** - `Expr : Expr() "+" Term() | Term() ;` is a compile
   error (`Rule Expr ... is left recursive`). Use repetition and fold in a
   reducer: `Expr : Term() ("+" Term())* ;`.
4. **The whole input must match.** Trailing tokens are a syntax error at the
   first unread token, with what could have continued as "expected".

Precedence ladders, right-associativity, unary operators:
[references/patterns.md](references/patterns.md).

## Reducers - the shape of `$children`

Full detail: [references/reducers.md](references/reducers.md).

```pp3
Number -> { return (int) $children->value; }
  : <T_DIGIT>
  ;
```

| Rule body                                   | `$children`                                   |
|---------------------------------------------|-----------------------------------------------|
| one kept token `<T_X>`                      | that `TokenInterface`                         |
| choice `a \| b`                             | whatever the matched alternative gives (a value, or an array if it is a sequence) |
| `x?` alone                                  | the value, or `[]` when absent                |
| sequence, `*`/`+`/`{}` repetition, a lone `Rule()` or `::T_X::` | a flat **array** (predicates and discarded tokens add nothing) |

- **Arrays are spliced into the parent's array** (keys dropped). A rule that
  must stay one item returns an object or scalar, never an array.
- **`return null` means "no reducer"** - the children pass up unchanged.
  `false`, `0`, `''` are real values.
- Shorthands: `$offset`/`$begin`, `$length`, `$end`, `$source`, `$content`,
  `$rule`; `$ctx` is the `Context`. `$offset` spans kept tokens only.
- Write class names fully qualified (`new \App\Ast\Call(...)`); `$this` exists
  only in a generated parser.
- Reducers run after the whole input is recognized; they cannot steer parsing.

## @error - custom messages

Full detail: [references/error-messages.md](references/error-messages.md).

```pp3
Call : <T_NAME> "(" Arguments()? ")" @error("the argument list is never closed") ;
```

- Written **after** the element it describes, or after the rule name (before
  `-> {...}`). One string argument; placeholders `{token} {name} {value}
  {offset} {line} {column} {expected} {expected_list}`; `{{` for a brace,
  `\"` for a quote.
- It fires only once the rule has been **entered**: never on the first element
  of a rule, an alternative or a repetition turn, never on `x?`/`x*`, never in a
  predicate - all compile errors ("can never report the message it carries").
- The innermost message wins; a failure that got further into the input beats
  a shallower message. A message on the root rule covers everything
  undescribed, trailing input included.

## Gotchas (all verified)

- `%token T_TRUE true // comment` **fails to compile** (`unexpected "true "
  (T_NAME)`): a trailing `//` comment after a pattern spelled like a word.
  Put the comment on its own line, or end the pattern with `\b`.
- A `.pp2` habit on a token line (`%token T_A a -> T_B`, `%skip ... -> state`)
  is a syntax error; rules accept only `:` (not `=` or `::=`).
- `Rule()` without parentheses is not a rule reference; `<Rule>` is a token.
- `<T_X>` naming a `%skip` token: `refers to the hidden token`.
- A single-reference rule `A : B() ;` hands `A`'s reducer `[valueOfB]`, not
  the value.
- A choice whose alternative is a group `"(" Expr() ")"` hands over `[value]`;
  give the group its own rule with `-> { return $children[0]; }`.
- `~` cannot open a sequence or follow something optional (`<T_A>? ~ <T_B>`):
  compile error; write one alternative per case.
- In `getParser()` mode reducers run in the global namespace: short class names
  only resolve in a generated parser with imports (`phplrt-compiler`).
- Writing grammars through shell heredocs/`printf` can eat backslashes
  (`'\\'` becomes `'\'` and swallows the rest of the file). Use a real file.

## Checklist

- [ ] `%pragma root` set in the main file.
- [ ] Every keyword / multi-char operator declared above the pattern that would
      swallow it; keywords end with `\b` or a lookahead.
- [ ] No pattern can match an empty string; no literal spaces in patterns.
- [ ] No inline `"keyword"` that an earlier `%token` already matches.
- [ ] Longer alternatives first; no `x* x`; no left recursion.
- [ ] Samples tried: valid, empty, truncated, trailing junk, keyword-as-name.
- [ ] Each reducer checked against the `$children` shape table; grouping rules
      return objects, not arrays.
- [ ] `phplrt check -v` exits 0 and the rule count looks right.
- [ ] Parser generated and committed (`phplrt-compiler`).

## References

- [references/tokens-and-lexer.md](references/tokens-and-lexer.md) - declaration
  line, order, fragments, states, actions, channels, shared tokens, `%lexer`.
- [references/rules-and-semantics.md](references/rules-and-semantics.md) -
  statements, quantifiers, predicates, adjacency, PEG behaviour, kept rules.
- [references/reducers.md](references/reducers.md) - `$children` in depth,
  variables, AST building, nested-lexer tokens, generated-code concerns.
- [references/error-messages.md](references/error-messages.md) - `@error`
  placement, placeholders, which message wins.
- [references/includes-and-pragmas.md](references/includes-and-pragmas.md) -
  splitting a grammar, every `%pragma`.
- [references/patterns.md](references/patterns.md) - expression precedence,
  lists, keywords, strings, comments, qualified names, docblocks.
- [references/diagnostics.md](references/diagnostics.md) - compile and parse
  error messages mapped to causes and fixes.
