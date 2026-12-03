# `%include` and `%pragma`

## Contents

- [%include](#include)
- [Splitting a grammar](#splitting-a-grammar)
- [%pragma root](#pragma-root)
- [PCRE flags](#pcre-flags)
- [Compiler passes](#compiler-passes)

## %include

```pp3
%include grammar/lexemes
%include grammar/expressions.pp3
```

- The path is relative to **the file the `%include` is written in**.
- The `.pp3` extension may be omitted.
- A file included from several places is read **once**, so every part may
  `%include lexemes` itself without duplicating tokens.
- Declarations land exactly where the `%include` stands. That matters for
  token order (first match wins) and for the default root.
- A missing file is a `GrammarNotFoundException` naming the path.
- The value is one non-space word: no quotes, no spaces in paths.

## Splitting a grammar

A layout that scales (it is how the PP3 grammar describes itself):

```
grammar.pp3                  %include + %pragma root + the top rule
grammar/lexemes.pp3          %fragment, %skip, %token - all of them, in order
grammar/expressions.pp3      %include lexemes, then rules
grammar/statements.pp3       %include lexemes, then rules
```

```pp3
// grammar.pp3
%include grammar/lexemes
%include grammar/expressions
%include grammar/statements

%pragma root Program

Program : Statement()* ;
```

- Keep **all tokens in one file**, in priority order. Tokens spread across
  files get their order from include order, which is easy to break.
- Inline tokens are added where their rule is read - one more reason to keep
  keywords as named tokens in `lexemes.pp3`.
- Rules reference each other freely across files.
- Put `%pragma root` in the main file only.

## %pragma root

```pp3
%pragma root Program
```

Sets the start rule. Without it, the first rule read is the root - after an
`%include` reshuffle, possibly some helper rule, and everything unreachable
from it is silently dropped. `phplrt check -v` then shows a tiny `After` rule
count. A root naming an undefined rule is a compile error.

`%pragma root` may appear anywhere in the file, before or after the rule.

## PCRE flags

```pp3
%pragma lexer.pcre.flag     i          // or Caseless
%pragma lexer.pcre.disable  u          // or Utf8
```

Applies to the whole lexer pattern (every state). Default: `S`, `u`, `s`, `m`.
The value is a PCRE modifier letter or a `RegexModifier` case name
(`Caseless`, `Multiline`, `DotAll`, `Extended`, `Utf8`, `Ungreedy`, ...);
an unknown one is `Unrecognized PCRE modifier "q"`.

Common choices:

- `lexer.pcre.flag i` - a case-insensitive language. To make only some tokens
  case-insensitive, use `(?i)` inside those patterns instead.
- `lexer.pcre.disable s` - `.` stops at newlines; useful for line-oriented
  tokens, but check every `.*?` that was meant to span lines.
- `lexer.pcre.disable u` - read bytes instead of UTF-8 code points.
- `lexer.pcre.flag x` - **avoid**: patterns cannot contain spaces anyway, and
  `#` would start a comment inside every pattern.

## Compiler passes

```pp3
%pragma parser.check    \App\Grammar\NoLeftFactoringPass
%pragma lexer.optimize  \App\Grammar\MergeKeywordsPass
%pragma parser.disable  \Phplrt\Parser\Builder\Compiler\NestedConcatenationParserCompilerPass
```

| Pragma                         | Runs the class as a ... pass                    |
|--------------------------------|-------------------------------------------------|
| `lexer.pass` / `parser.pass`   | normalizing                                     |
| `lexer.check` / `parser.check` | checking                                        |
| `lexer.optimize` / `parser.optimize` | optimizing                                |
| `lexer.complete` / `parser.complete` | checking after optimization               |
| `lexer.disable` / `parser.disable`   | removes a registered (e.g. built-in) pass |

- The class is instantiated with no arguments and must implement
  `Phplrt\Lexer\Builder\Compiler\LexerCompilerPassInterface` or
  `Phplrt\Parser\Builder\Compiler\ParserCompilerPassInterface`; it must be
  autoloadable when the grammar is compiled. Wrong class or interface is a
  compile error at that line.
- Passes run at compile time only; nothing of them reaches the generated parser.
- Writing a pass is `phplrt-lexer-builder` / `phplrt-parser-builder`.

Any other pragma name is `Unrecognized pragma "x"`.
