# Rules and PEG semantics

How rule bodies are written and how the parser executes them. The runtime
parser itself (`Context`, `analyze()`, `withInitial()`) is `phplrt-parser`;
the same rules declared from PHP are `phplrt-parser-builder`.

## Contents

- [Rule declaration](#rule-declaration)
- [Statements](#statements)
- [Quantifiers](#quantifiers)
- [Predicates `&` and `!`](#predicates--and-)
- [Adjacency `~` and `!~`](#adjacency--and-)
- [How the parser runs: PEG](#how-the-parser-runs-peg)
- [Kept rules `#` and entry points](#kept-rules--and-entry-points)
- [What the optimizer does to rules](#what-the-optimizer-does-to-rules)
- [Parser-side compile checks](#parser-side-compile-checks)

## Rule declaration

```
[#]Name [@error("...")] [-> { php }] : body [;]
```

- The separator is `:` only; `=`, `::=` and `->` as separator are syntax errors.
- The trailing `;` is optional, but write it - it makes multi-line rules
  unambiguous to read.
- The order of the optional parts is fixed: kept marker, name, annotations,
  reducer, colon. `Rule -> {...} @error("...") :` is a syntax error.
- Names: `PascalCase` by convention; must be unique (`Rule name of ... is not
  unique`). Rules may be referenced before they are declared and from any
  included file.
- The default root is the first rule read - fragile with `%include`; set
  `%pragma root`.

## Statements

| Statement       | Meaning                                                        |
|-----------------|----------------------------------------------------------------|
| `<T_X>`         | read token `T_X`, keep it                                      |
| `::T_X::`       | read token `T_X`, discard it                                   |
| `Rule()`        | read rule `Rule` - the `()` is what makes it a rule reference  |
| `"text"`        | anonymous token for literal text (nothing is special inside but `\"`) |
| `/regex/`       | anonymous token for a pattern (escape `/` as `\/`; `/\//` is a lone slash, `//` opens a comment) |
| `a b c`         | sequence: all, in order                                        |
| `a \| b`        | ordered choice                                                 |
| `( ... )`       | group                                                          |

Keep what carries information (names, numbers, literals, operators you need to
tell apart), discard what only holds syntax together. A kept operator lets one
rule cover several operators: `Term() ((<T_PLUS> | <T_MINUS>) Term())*`.

Inline tokens are convenient for punctuation; their placement rules are in
[tokens-and-lexer.md](tokens-and-lexer.md#inline-tokens-and-where-they-land).

## Quantifiers

On a token, rule reference or group:

| Written    | Count             |
|------------|-------------------|
| `e?`       | 0 or 1            |
| `e*`       | 0 or more         |
| `e+`       | 1 or more         |
| `e{3}`     | exactly 3         |
| `e{2,5}`   | 2 to 5            |
| `e{2,}`    | 2 or more         |
| `e{,5}`    | 0 to 5            |

`{3,1}` is a compile error (`cannot be repeated from 3 to 1 times`).
Repetitions are greedy and possessive - see PEG below.

## Predicates `&` and `!`

Look at what follows **without consuming it**; nothing lands in `$children`.

```pp3
%skip  T_WHITESPACE  \s++
%token T_NAME        [a-z]++
%token T_LP          \(
%token T_RP          \)

%pragma root Items

Items : (Call() | Variable())* ;

Call     : <T_NAME> ::T_LP:: ::T_RP:: ;
Variable : <T_NAME> !::T_LP:: ;          // a name that is not followed by "("
```

- `&e` continues only if `e` matches here, `!e` only if it does not.
- The prefix applies to the quantified statement: `&<T_DIGIT>+` looks ahead
  at one or more digits.
- It is a real match attempt: `!Expression()` parses a whole expression and
  throws it away. Look ahead at a token where possible.
- A rule made only of a predicate (`R : &<T_A> ;`) reads nothing; the input is
  then left unread and the parse fails.
- `@error` inside a predicate is a compile error.

Typical uses: refuse a position that belongs to another rule (`Variable`
above), commit to a branch cheaply (`&::T_FN:: Closure()`), stop a repetition
before a terminator (`(!::T_END:: Statement())*`).

## Adjacency `~` and `!~`

Skipped whitespace never reaches the parser, so `Some\Any` and `Some \ Any`
are the same three tokens. `~` between two statements requires that **nothing**
stands between their tokens in the source; `!~` requires that **something**
does.

```pp3
%skip  T_WHITESPACE    \s++
%skip  T_COMMENT       /\*.*?\*/
%token T_NAME          \w++
%token T_NS_SEPARATOR  \\

%pragma root Names

Names : Name()* ;

Name -> {
    $parts = \array_map(static fn($token) => $token->value, $children);

    return \implode('\\', $parts);
}
  : ::T_NS_SEPARATOR:: ~ Relative()
  | Relative()
  ;

Relative : (<T_NAME> ~ ::T_NS_SEPARATOR:: ~)* <T_NAME> ;
```

`Some\Any \Ololo\Trololo` gives `['Some\Any', 'Ololo\Trololo']`;
`Some \ Any` is an error; `a/* x */\b` is two names - a comment counts as
"something in between", as does whitespace or a channel token (even one the
next statement reads by name).

- `~` compares the token **behind** it, so it cannot open a sequence, and the
  statement before it cannot be optional - both compile errors. Write one
  alternative per case instead (as `Name` does for the leading separator).
- A sequence may **end** with `~`: in a repetition it ties each turn to the next.
- `!~`: `Argument : <T_NAME> !~ <T_NUMBER> ;` accepts `x 42`, rejects `x42`.
- Like a predicate it reads nothing and adds nothing to `$children`.

Prefer the lexer when the construct is regular - one token per spelling gives
better errors and no backtracking:

```pp3
%token T_NAME_FULLY_QUALIFIED  (\\\w++)++
%token T_NAME_QUALIFIED        \w++(\\\w++)++
%token T_NAME                  \w++
```

Keep `~` for recursive structures or for token pairs that must be adjacent in
one rule and apart in another.

## How the parser runs: PEG

The parser is a recursive-descent PEG parser. Four consequences:

**1. Ordered choice, committed on success.** Alternatives are tried left to
right; the first that matches is final, even if something later then fails.

```pp3
Expression : Name() | Call() ;   // ✘ "f(a)": Name reads "f", then "(" is unexpected
Expression : Call() | Name() ;   // ✔ the longer construct first
```

A choice does backtrack while an alternative *fails*: in
`R : <T_A> <T_B> | <T_A> <T_C> ;` input `a c` fails the first alternative at
`c` and matches the second. Factoring the common prefix
(`<T_A> (<T_B> | <T_C>)`) is faster and gives a better error.

**2. Repetition is greedy and never gives back.**

```pp3
R : <T_N>* <T_N> ;    // ✘ never matches: the star takes every T_N
R : <T_N>+ ;          // ✔
```

A turn that fails halfway is rewound, which is what makes optional trailing
separators work:

```pp3
Arguments : <T_NAME> (::T_COMMA:: <T_NAME>)* ::T_COMMA::? ;   // a, b, c,  ✔
```

**3. No left recursion.** A rule that can reach itself before reading a token
is rejected at compile time - directly or through other rules:

```
Rule Expr = (...) | <name is "T_N"> is left recursive: Expr -> (...) -> Expr
```

Rewrite as repetition and build the tree in the reducer
([patterns.md](patterns.md#expression-precedence)). Right recursion
(`Power : Primary() ("**" Power())?`) is fine.

**4. The root must consume the whole input.** If the root matches a prefix, the
error points at the first token it did not read and lists what could have
continued there. An empty input is valid only if the root can match nothing.

Error position: the parser reports the **furthest** position any attempt
reached, with the tokens expected there - usually the real culprit, sometimes
deep inside an alternative that was eventually abandoned.

## Kept rules `#` and entry points

```pp3
#Union : Name() ("|" Name())* ;
```

- The rule is never inlined, merged or removed, even if unreachable.
- It becomes a public constant of the generated parser (`MyParser::Union`).
- The runtime parser can start there: `$parser->withInitial(MyParser::Union)`
  on a `Phplrt\Parser\Parser`. A generated class exposes only `parse()`, so do
  it from a subclass through its protected `$parser` property:

  ```php
  final readonly class TypeParser extends CompiledTypeParser
  {
      public function parseUnion(ReadableInterface $source): mixed
      {
          return $this->parser->withInitial(self::Union)->parse($source);
      }
  }
  ```

- Mark only the rules you start at; marking costs the optimizations. Behaviour
  and reducer input are unchanged.
- `#` goes before the rule name in its declaration, never at a reference
  (`Type : #Union() ;` is a syntax error).

## What the optimizer does to rules

Unmarked rules may be inlined into their parent, merged with identical rules,
or dropped when unreachable from the root and kept rules. Reducers and
`@error` messages survive this - the optimizer never changes what a rule
recognizes or what its reducer receives. It does explain `check -v` numbers:
`Rules: Loaded 11 / After 6` is normal; `After 1` on a large grammar means the
root points at the wrong rule.

## Parser-side compile checks

Compile errors: undefined rule (`refers to the rule named "X", which has not
been defined`), undefined token (`refers to the token, which is not recognized
by the lexer`), hidden token referenced, left recursion (also through a chain of rules), duplicate names, invalid range, misplaced `~`, unreportable `@error`. **Not** caught:
unreachable alternatives because of ordering, `x* x`, keyword shadowing. Test
with input.
