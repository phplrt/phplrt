# Diagnostics: messages, causes, fixes

Messages as the compiler and parser print them (abbreviated). To see them with
file, line and a caret, catch the exception and print it with
`phplrt-error-reporting`.

## Contents

- [The grammar file does not parse](#the-grammar-file-does-not-parse)
- [Lexer declarations](#lexer-declarations)
- [Rules](#rules)
- [@error and pragmas](#error-and-pragmas)
- [Parsing input](#parsing-input)
- [Compiles, but parses the wrong thing](#compiles-but-parses-the-wrong-thing)

## The grammar file does not parse

`UnexpectedTokenException: Syntax error, unexpected ...` while loading the
grammar means the `.pp3` text itself is malformed.

| Message fragment                                   | Cause / fix                                                         |
|----------------------------------------------------|---------------------------------------------------------------------|
| `unexpected "]++" (T_PATTERN)`                     | a literal space inside a pattern: `[a-z ]++` -> `[a-z\x20]++`       |
| `unexpected "true " (T_NAME)` on a `%token` line   | trailing `// comment` after a word-like pattern; move the comment up or write `true\b` |
| `unexpected "-> channel(x)" (T_ACTIONS)`           | actions on a `%skip`; use `%token ... -> channel(x)`                |
| `unexpected "a " (T_NAME)` on `%token T_A a -> T_B`| PP2-style action; PP3 writes `-> state(x)`, `-> exit()`             |
| `unexpected "s:" (T_STATE)`                        | a `%fragment` with a state prefix; fragments are stateless          |
| `unexpected ";" (T_SEMICOLON), T_PARENTHESIS_OPEN expected` | rule reference without `()`: `Foo` -> `Foo()`             |
| `unexpected "@error" (T_ANNOTATION), T_COLON expected` | `@error` after the reducer; write `Rule @error(..) -> {..} :`   |
| `unexpected "#" (T_HASH)`                          | `#` at a reference (`#Rule()`); it belongs to the declaration       |
| `unexpected end of input, T_COLON expected`        | an unbalanced `{`/quote in a reducer swallowed the rest of the file (check `'\\'` survived your editor/shell) |
| `unexpected "=" ...` / `"::=" ...`                 | rules are `Name : body ;`                                            |

## Lexer declarations

| Message                                                                 | Fix                                              |
|-------------------------------------------------------------------------|--------------------------------------------------|
| `Missing terminating ] ... in /[a/ (T_A) token definition` (any PCRE error) | fix the regex                                |
| `Token name of ... (T_A) is not unique`                                 | rename                                           |
| `The ... token definition recognizes the same fragment as ... declared before it` | two tokens (or an inline `"x"` and a token) with the same literal; reuse the named one |
| `Token definition ... does not make sense, since higher priority /.+/ ... was defined earlier` | move the catch-all last      |
| `A token recognizing nothing cannot be declared`                        | empty inline token `""` or `//`                  |
| `The ... expression refers to the "X" fragment, which has not been declared` | typo in `(?&X)` or missing `%fragment`      |
| `The /(?&B)/ (A) fragment is written of itself`                         | fragment cycle                                   |
| `The "A" fragment has already been declared`                            | duplicate `%fragment`                            |
| `Unrecognized token action "skip"`                                      | only `state(x)`, `exit()`, `channel(x)`          |
| `The "state" action of a token expects a value` / `"exit" ... expects no value` | `state(name)`, `exit()`                  |
| `A token is read once, so the "exit" action cannot be applied after the "state" one` | one move per token                  |
| `Token definition ... is read along with the "x" lexer, which has not been defined` | no `x:` tokens / `%lexer x`, or `state(x)` from a named state (states nest one level) |
| `Token definition ... cannot end the reading of a lexer no other lexer calls` | `exit()` on an initial-state token          |
| `The "x" lexer is written of no code at all`                            | `%lexer x -> {}`; give an expression             |

## Rules

| Message                                                                 | Fix                                              |
|-------------------------------------------------------------------------|--------------------------------------------------|
| `Rule ... refers to the rule named "X", which has not been defined`     | typo, missing `%include`, or wrong `%pragma root` |
| `Rule <name is "T_X"> refers to the token, which is not recognized by the lexer` | undeclared token (or `<Rule>` instead of `Rule()`) |
| `Rule ... refers to the hidden token ..., which does not reach the parser` | `%skip` token used in a rule; make it a channel token or drop it |
| `Rule X ... is left recursive: X -> ... -> X`                           | rewrite as repetition ([patterns.md](patterns.md#expression-precedence)) |
| `Rule name of ... is not unique`                                        | two rules with one name (check included files)   |
| `Rule ... cannot be repeated from 3 to 1 times`                         | `{min,max}` with min > max                       |
| `Rule ~ compares the token behind it, so it cannot open the sequence ...` | `~` first in a rule/alternative               |
| `Rule ~ compares the token behind it, but (...) of the sequence ... may be recognized without reading one` | optional before `~`; one alternative per case |
| `The reducer of the rule R cannot be compiled: syntax error, ...`       | PHP error in `-> { }` (reported by `getParser()`, not by `phplrt compile`) |

## @error and pragmas

| Message                                                                 | Fix                                              |
|-------------------------------------------------------------------------|--------------------------------------------------|
| `Rule ... can never report the message it carries: <reason>`            | move it ([error-messages.md](error-messages.md#when-it-fires)) |
| `Unrecognized annotation "@x"`                                          | only `@error` exists                             |
| `The "@error" annotation expects 1 value(s), 2 given`                   | one string                                       |
| `Unrecognized placeholder "{x}" ...`                                    | use a listed placeholder or `{{x}}`              |
| `Unrecognized pragma "x"`                                               | see [includes-and-pragmas.md](includes-and-pragmas.md) |
| `Unrecognized PCRE modifier "q" given to the "%pragma lexer.pcre.flag"` | letter or `RegexModifier` name                   |
| `The class "\App\X" given to the "%pragma parser.check" does not exist` | autoload it at compile time, or fix the name     |
| `x: failed to open stream: No such file or directory` (`GrammarNotFoundException`) | `%include` path is relative to the including file |

## Parsing input

| Message                                                                 | Meaning                                          |
|-------------------------------------------------------------------------|--------------------------------------------------|
| `Syntax error, unexpected "x" (T_X), T_A or T_B expected`               | the furthest point any attempt reached, and what could follow there |
| `Syntax error, unexpected "x" (T_X)` with nothing expected              | the root matched and input remains, but nothing could continue (often a choice committed too early) |
| `... unexpected end of input, ...`                                      | input ended inside a construct                   |
| `... unexpected "@" (unknown token) ...`                                | no pattern matches the text there                |
| `LexicalErrorException: Unrecognized "..." (unknown token)`             | same, reported by the lexer                      |
| `Token "" (T_X) matches an empty string, which makes the lexer unable to advance` | a pattern that can match nothing        |
| `Using $this when not in object context`                                | `$this` in a reducer under `getParser()`; works only in a generated parser |

## Compiles, but parses the wrong thing

- **A keyword parses as a name / never matches** - declared after `T_NAME`, or
  inline `"kw"` in a rule below `T_NAME`. Declare it as a token above.
- **`trueish` splits into two tokens** - keyword without `\b` / lookahead.
- **`f(a)` fails at `(` although a `Call` rule exists** - a shorter alternative
  (`Name()`) comes first in the choice.
- **`<x>* <x>` never matches** - greedy repetition; use `<x>+`.
- **Whole branches of the grammar have no effect, `check -v` shows few rules**
  - wrong or missing `%pragma root`.
- **Reducer gets an array where it expected one value** (or a value in a
  `foreach`) - see the `$children` table in [reducers.md](reducers.md).
- **A list rule's items appear in the parent among other values** - an array
  return value was flattened; return an object.
- **`"unterminated` parses** - a state ended at end of input without its
  `exit()` token; check in the reducer or use a single-token pattern.
