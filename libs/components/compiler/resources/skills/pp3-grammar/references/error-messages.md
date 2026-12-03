# Custom error messages: `@error`

By default a syntax error names the token the parser stopped at and what it
expected there:

```
Syntax error, unexpected "," (T_COMMA), T_NAME or T_STRING expected
```

`@error("...")` replaces that with a sentence of yours. The message is compiled
into the parser's message table, so it works in a generated parser with only
the runtime installed. Rendering errors with a source snippet, and how the
exception reaches the caller, is `phplrt-error-reporting`.

## Contents

- [Where it is written](#where-it-is-written)
- [When it fires](#when-it-fires)
- [Which message wins](#which-message-wins)
- [Placeholders](#placeholders)
- [Compile-time checks](#compile-time-checks)
- [A worked example](#a-worked-example)

## Where it is written

After the element it describes - a token, a rule reference, a group, a
quantified statement, a predicate:

```pp3
Call : <T_NAME> "(" Arguments()? ")" @error("the argument list is never closed") ;
```

After the rule name, to describe the whole rule; it comes before the reducer:

```pp3
Statement @error("a statement is expected") -> { return $children; }
  : Assignment()
  | Return()
  ;
```

Exactly one non-empty string argument. Inside it, `\"` is a quote and `{{`
a literal `{`. The annotation needs its parentheses: a bare `@error` is a
syntax error. `@error` is the only annotation; any other name is
`Unrecognized annotation "@x"`.

## When it fires

A message describes an element of a rule **that has been entered** and could not
be finished. The rule is entered by its first element; so:

```pp3
Call : <T_NAME> @error("...") ::T_LP:: ;   // ✘ compile error: first element decides entry
Call : <T_NAME> ::T_LP:: @error("...") ;   // ✔ fires on "f" followed by anything but "("
```

The same holds for the first element of an alternative and of a repetition
turn, but a later element of a turn is fine:

```pp3
Arguments : Argument() (::T_COMMA:: Argument() @error("an argument is expected after a comma"))* ;
```

`f(1,` then reports `an argument is expected after a comma`.

Rejected at compile time with `Rule ... can never report the message it
carries: <reason>`:

| Written                                   | Reason given                                               |
|-------------------------------------------|------------------------------------------------------------|
| on the first element of a rule/alternative | rejected by this very token before it is entered          |
| on `x?` or `x*`                           | recognized even when the input does not match it           |
| on the first element inside `( ... )*`    | nothing reports the failure of a rule written in this place |
| inside a predicate, or on a rule used only in one | a predicate only looks ahead and reports nothing      |

A rule-level message (`Rule @error(...) :`) is allowed on any rule; it fires
when the rule was entered and failed. The **root** rule's message is special: it
covers every failure no inner message describes, including input left unread
after the root matched:

```pp3
%skip  T_WS  \s++
%token T_A   a

%pragma root R

R @error("only a list of a is allowed, got {token}") : <T_A>+ ;
```

`a b` gives `only a list of a is allowed, got "b" (unknown token)`.

## Which message wins

- **Innermost wins**: when nested rules all carry messages, the deepest one
  that applies is reported.
- **Furthest wins**: a plain syntax error that got further into the input beats
  a message attached to an earlier, shallower point. A message fires only when
  its element really is where parsing stalled.
- The exception is `Phplrt\Parser\Exception\UnexpectedTokenException`
  either way; a grammar message gives it a non-zero code (the rule id + 1).

## Placeholders

Filled from the token the parser stopped at:

| Placeholder       | Value                                              |
|-------------------|----------------------------------------------------|
| `{token}`         | the token described in full: `"42" (T_NUMBER)`, `end of input` |
| `{name}`          | its name: `T_NUMBER`, `EndOfInput`                 |
| `{value}`         | its text (empty at end of input)                   |
| `{offset}`        | byte offset                                        |
| `{line}`, `{column}` | position                                        |
| `{expected}`      | expected tokens, shortened: `T_A, T_B, T_C (+1 more)` |
| `{expected_list}` | all expected tokens: `T_A, T_B, T_C or T_D`        |

`{value}` and `{token}` describe the *unexpected* token, not the one before it:
`"=" is expected after the name {value}` on `name 42` reads `... after the
name 42`. Prefer `{token}`. An unknown placeholder is a compile error listing
the valid ones.

## Compile-time checks

`UnsupportedAnnotationException` for: an unknown annotation, a wrong number of
arguments (`expects 1 value(s), 2 given`), an empty message, two `@error` on
the same element or rule, an unknown placeholder. `CompilationFailedException`
for a message that can never be reported (table above).

## A worked example

```pp3
%skip  T_WS     \s++
%token T_NAME   [a-z]++
%token T_NUM    \d++
%token T_LP     \(
%token T_RP     \)
%token T_COMMA  ,

%pragma root Program

Program @error("a call is expected, got {token}") : Call()* ;

Call -> { return $children[0]->value; }
  : <T_NAME>
    ::T_LP::
    Arguments()?
    ::T_RP:: @error("the argument list is never closed, {expected} expected at line {line}, column {column}")
  ;

Arguments : Argument() (::T_COMMA:: Argument() @error("an argument is expected after a comma"))* ;

Argument : <T_NUM> | <T_NAME> ;
```

| Input          | Result                                                                  |
|----------------|-------------------------------------------------------------------------|
| `f(1, 2) g()`  | `['f', 'g']`                                                            |
| `f(1, 2`       | `the argument list is never closed, T_RP or T_COMMA expected at line 1, column 7` |
| `f(1,`         | `an argument is expected after a comma`                                 |
| `42`           | `a call is expected, got "42" (T_NUM)`                                  |
