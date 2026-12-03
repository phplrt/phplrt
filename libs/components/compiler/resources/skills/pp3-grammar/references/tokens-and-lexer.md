# Tokens and the lexer

Everything a `.pp3` file says about cutting text into tokens. The runtime side
(what a token object looks like, `TokenEmbedding`, channels at runtime, writing a
`LexerInterface`) is `phplrt-lexer`; the same declarations from PHP are
`phplrt-lexer-builder`.

## Contents

- [The declaration line](#the-declaration-line)
- [Order: first match wins](#order-first-match-wins)
- [Keywords and identifiers](#keywords-and-identifiers)
- [Inline tokens and where they land](#inline-tokens-and-where-they-land)
- [%skip](#skip)
- [Fragments](#fragments)
- [PCRE flags and regex details](#pcre-flags-and-regex-details)
- [States and actions](#states-and-actions)
- [Channels](#channels)
- [Shared tokens `*:`](#shared-tokens-)
- [External lexers `%lexer`](#external-lexers-lexer)
- [Lexer-side compile checks](#lexer-side-compile-checks)

## The declaration line

```
%token  [state:]NAME  pattern  [-> action(arg), action()]  [// comment]
%skip   [state:]NAME  pattern                              [// comment]
%fragment       NAME  pattern                              [// comment]
```

- A declaration is **one line**, read by a lexer of its own that stops at the
  line break. Parts are separated by horizontal whitespace.
- The **name** is `[a-zA-Z_][a-zA-Z0-9_]*`. Convention: `T_SCREAMING_CASE` for
  tokens, `SCREAMING_CASE` without `T_` for fragments.
- The **pattern** is a raw PCRE body: no delimiters, no trailing flags, and **no
  literal space** - whitespace ends the pattern. Write `\x20`, `\s` or `\h`:

  ```pp3
  %token T_TEXT  [a-z\x20]++   // ✔  ([a-z ]++ would split the line)
  ```

- Anything else on the line is a syntax error. A pattern may begin with `->` or
  `//` (`%skip T_COMMENT //[^\n]*+` is a pattern, not a comment).
- A `//` comment after the declaration is allowed **except** right after a
  pattern spelled like a plain word: `%token T_TRUE true // x` fails with
  `unexpected "true " (T_NAME)`. Put the comment on the line above, or write
  `true\b // x`.

Token names must be unique (`Token name of ... is not unique`), and two tokens
with the same literal pattern are rejected
(`... recognizes the same fragment as ... declared before it`).

## Order: first match wins

All patterns of a state are compiled into one PCRE alternation in declaration
order (plus inline tokens, see below). At each position the **first** pattern
that matches wins - not the longest:

```pp3
%token T_POW   \*\*    // ✔ before T_MUL
%token T_MUL   \*
%token T_LE    <=
%token T_LT    <
```

The compiler catches only one case of shadowing: a pattern after a bare `.+` or
`.*` (`does not make sense, since higher priority ... was defined earlier`).
Every other shadowed token compiles and is simply never produced.

Use possessive quantifiers (`++`, `*+`) in token patterns: a token never needs
to give characters back, and they avoid catastrophic backtracking.

**Never let a pattern match the empty string** (`a*`, `(x)?`). It compiles, and
the lexer throws `Token "" (T_X) matches an empty string, which makes the lexer
unable to advance` the first time that pattern wins at a position.

## Keywords and identifiers

A keyword must be declared **above** the identifier pattern, and must not match
the prefix of a longer identifier:

```pp3
%skip  T_WHITESPACE  \s++
%token T_IF          if\b
%token T_ELSE        else\b
%token T_NAME        [a-z_][a-z0-9_]*+
```

- `\b` works when identifiers are `\w`. When they may contain other characters
  (`-`, `$`, non-ASCII bytes), use a lookahead built from the identifier tail,
  ideally as a fragment:

  ```pp3
  %fragment IDENT_TAIL   [a-zA-Z0-9_\-]
  %fragment KEYWORD_END  (?!(?&IDENT_TAIL))

  %token T_IS     is(?&KEYWORD_END)
  %token T_NAME   [a-zA-Z_](?&IDENT_TAIL)*+
  ```

- Case-insensitive keywords: `(?i)true\b` or `(?i:true)\b` - the inline flag
  stays inside that token. `%pragma lexer.pcre.flag i` makes every token
  case-insensitive.
- A keyword is reserved everywhere once it is a token. Where a keyword must
  also be usable as a name, accept both in the rule:
  `PropertyName : <T_NAME> | <T_IF> | <T_ELSE> ;`.

## Inline tokens and where they land

`"text"` (literal) and `/regex/` (pattern) inside a rule declare an anonymous,
always-discarded token. The same inline text in several rules is one token.

**An inline token is added to the lexer when its rule is read**, i.e. after
every `%token` declared above that rule and only in the initial state:

```pp3
%skip  T_WS    \s++
%token T_NAME  [a-z]++

Value : "true" | <T_NAME> ;   // ✘ "true" is lexed as T_NAME, the literal never matches
```

Nothing reports this. Inline tokens are safe for punctuation that no declared
pattern can match (`"("`, `","`, `"="`); declare keywords and anything a
generic pattern could swallow as named tokens. If the rule is written *above*
the `%token T_NAME`, the literal wins instead - including inside `trueish`,
which then lexes as `true` + `ish`.

An inline token equal to a declared one is an error, not a reuse:
`%token T_IF if` plus `"if"` in a rule gives
`The "if" token definition recognizes the same fragment as the /if/ (T_IF) one`.
The comparison sees through escapes, so `%token T_LP \(` plus `"("` clashes
too. Per grammar, pick one style for each piece of punctuation: named
(`::T_LP::`) or inline (`"("`).

Error messages show inline tokens by their text: `"," or "]" expected`.

## %skip

```pp3
%skip  T_WHITESPACE  \s++
%skip  T_COMMENT     //[^\n]*+
%skip  T_BLOCK       /\*.*?\*/
```

A skipped token is matched (offsets stay right) and dropped before the parser.
Consequences:

- A rule cannot name it: `refers to the hidden token ..., which does not reach the parser`.
- It cannot carry actions (`%skip T_X x -> ...` is a syntax error). A comment
  that needs its own lexer, or that some rule wants to read, is a `%token` on a
  channel instead (below).
- Skipped tokens of a state do not appear in a `TokenEmbedding`'s children.
- `%skip X` is the same as `%token X ... -> channel(Hidden)`.
- To forbid whitespace between two particular tokens, use adjacency `~` in the
  rule, or make the whole thing one token
  ([rules-and-semantics.md](rules-and-semantics.md#adjacency--and-)).

## Fragments

```pp3
%fragment DIGIT  [0-9]
%fragment EXP    [eE][+-]?(?&DIGIT)++

%token T_NUMBER  (?&DIGIT)++(?:\.(?&DIGIT)++)?(?&EXP)?
```

- `(?&NAME)` is replaced by `(?:pattern)`, so a quantifier after it applies to
  the whole piece. Nothing of a fragment reaches the compiled lexer.
- Order does not matter; fragments may live in another included file.
- A fragment belongs to every state, takes no `state:` prefix and no actions,
  and is not a token (`<DIGIT>` is an unknown token).
- Errors: an undeclared name (`refers to the "DIGT" fragment, which has not
  been declared`), a cycle (`is written of itself`), a duplicate.
- If the token itself declares a named group `(?<in>...)`, `(?&in)` is the PCRE
  recursion it already was and is left alone.

## PCRE flags and regex details

- The lexer pattern is compiled with `S u s m` by default: UTF-8, `.` matches
  newlines (so `/\*.*?\*/` spans lines - use `.*?` lazily), `^`/`$` match at
  line boundaries.
- Change it for the whole lexer with `%pragma lexer.pcre.flag X` /
  `%pragma lexer.pcre.disable X` (PCRE letter or the `RegexModifier` case
  name: `i`/`Caseless`, `x`/`Extended`, `u`/`Utf8`, ...). Disabling `u` makes
  the lexer read bytes, so `[\x80-\xff]` matches any non-ASCII byte.
- Capturing groups become `$token->captures` (numbered per token from 0), which
  saves re-parsing the value in a reducer: `"((?:[^"\\]|\\.)*+)"` puts the
  string body in `captures[0]`.

## States and actions

A `state:` prefix puts a token into a separate lexer that reads only that
state's tokens. Actions move the reading:

| Action       | Effect                                                         |
|--------------|----------------------------------------------------------------|
| `state(x)`   | hand reading to state `x`; everything it reads is carried by this token |
| `exit()`     | give reading back to the lexer that entered this state         |
| `channel(x)` | put the token on channel `x` (see below)                       |

```pp3
%skip  T_WHITESPACE   \s++
%token T_NUMBER       \d++

%token        T_QUOTE_OPEN   "        -> state(string)
%token string:T_ESCAPE       \\.
%token string:T_TEXT         [^"\\]++
%token string:T_QUOTE_CLOSE  "        -> exit()

%pragma root Values

Values : (<T_NUMBER> | <T_QUOTE_OPEN>)* ;
```

`1 "he\"llo" 2` gives `T_NUMBER`, then one `T_QUOTE_OPEN` token (a
`TokenEmbedding`) whose `children` are `T_TEXT "he"`, `T_ESCAPE "\""`,
`T_TEXT "llo"`, `T_QUOTE_CLOSE`, then `T_NUMBER`. The parser sees only
`T_QUOTE_OPEN`; inner tokens are never referenced by rules, the reducer walks
`$children->children` ([reducers.md](reducers.md#tokens-from-a-nested-lexer)).

Rules of states:

- **One level only.** `state(x)` is valid from the initial state; a token of a
  named state cannot enter another state (`is read along with the "x" lexer,
  which has not been defined`) and the initial state cannot `exit()` (`cannot
  end the reading of a lexer no other lexer calls`). Recursive structures
  (interpolation inside interpolation, nested comments) need a `%lexer`.
- **End of input ends a state silently.** `"unterminated` lexes as a
  `T_QUOTE_OPEN` with only a `T_TEXT` child. Check the last child in the
  reducer, or prefer a single-token string pattern when the string has no
  inner structure.
- Inline tokens exist only in the initial state; declare state tokens with
  `%token state:T_X`.
- Unknown state names in `state(x)` are a compile error; an unknown action
  (`-> skip()`), `state()` without a name, `exit(x)` with one, and two moves
  (`state(a), exit()`) are errors too. Action order does not matter:
  `-> state(string), channel(strings)`.
- A state that nothing enters is dropped.

Do not use states for things the parser handles: parentheses, blocks and lists
use the same tokens inside and out - they are rules.

## Channels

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

`/** doc */ a b` gives `['a <- /** doc */', 'b <- no docblock']`.

- A token on a channel of your own reaches the parser, but the parser **steps
  over it unless the current rule names it** - like `%skip`, only optional.
- A trailing channel token at the end of input is not an error.
- A channel token counts as "something in between" for `~` / `!~`.
- Built-in channel names: `Hidden` (= `%skip`), `Unknown`, `EndOfInput`.

## Shared tokens `*:`

```pp3
%skip  *:T_WHITESPACE  \s++
```

Adds the token to the initial state and to **every** named state, including
ones declared later or in other files. Inside a named state it is tried after
that state's own tokens. A `%lexer` state is left alone.

## External lexers `%lexer`

```pp3
%token T_PHP_OPEN  <\?php  -> state(php)

%lexer php -> { new \App\Lexer\PhpTokenLexer() }
```

- The body is a PHP **expression** (no `return`, no `;`) evaluating to a
  `Phplrt\Contracts\Lexer\LexerInterface`; `-> {}` is an error.
- That lexer reads from the position after the entering token and decides
  itself where to stop; no `exit()` token is involved and its end-of-input
  token is not carried over.
- It is the tool for what regexes cannot do: nested comments, heredocs,
  indentation, embedded languages, recursive interpolation. Writing one:
  `phplrt-lexer`.
- The class must be autoloadable both when the grammar is compiled in memory
  and wherever the generated parser runs.

## Lexer-side compile checks

Caught at compile time: invalid regex (PCRE's own message plus the token name),
duplicate token names, duplicate literal patterns, tokens after `.+`/`.*`,
unknown/recursive/duplicate fragments, state/action misuse, hidden tokens with
actions. **Not** caught: a token shadowed by an earlier pattern, a pattern that
can match the empty string, an unterminated state. Test with real input.
