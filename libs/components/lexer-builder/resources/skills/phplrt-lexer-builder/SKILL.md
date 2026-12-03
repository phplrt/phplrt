---
name: phplrt-lexer-builder
description: Assembles a phplrt lexer in PHP with LexerBuilder (package phplrt/lexer-builder) - addPattern/addValue token definitions, named fragments (?&NAME), RegexModifier flags (DotAll, Multiline, Utf8 on by default; Caseless, Extended...), the TokenDefinition API (hide/show, setChannel, setName, enter/exit transitions), lexer states via addLexer and hand-written lexers via addEmbeddedLexer, build() into a LexerBuilderResult and toLexer()/RuntimeLexerTransformer into a runtime Lexer, and the compile-time checks (duplicate names or patterns, excessive greed, invalid regex, unknown fragment, exit from the root lexer, hidden transitions) with their fixes. Use when declaring tokens from PHP code, prototyping a lexer, generating token lists at runtime, debugging why a token is never matched (declaration order wins, not length), or deciding between the builder and a .pp3 grammar. Runtime token details are in phplrt-lexer; the .pp3 spelling is in pp3-grammar.
---

# phplrt lexer builder

`Phplrt\Lexer\Builder\LexerBuilder` is the in-PHP way to describe tokens. It
validates the description and compiles it into one PCRE pattern plus tables
(`LexerBuilderResult`), which `toLexer()` turns into the runtime
`Phplrt\Lexer\Lexer`. What that lexer produces - tokens, channels,
`TokenEmbedding`, exceptions - is the `phplrt-lexer` skill.

## When to use it (and when not)

Use the builder when:

- the token set is only known at runtime (from config, a database, plugins);
- you are prototyping or testing a lexer quickly in PHP;
- you assemble a parser with `phplrt-parser-builder`, which takes the
  `LexerBuilderResult` and refers to its `TokenDefinition` objects.

Prefer a `.pp3` grammar (`pp3-grammar`) compiled into a committed parser class
(`phplrt-compiler`) for anything you ship. The builder is a **dev-time**
dependency (`composer require --dev phplrt/lexer-builder`; it pulls in
`phplrt/exception` and `psr/log`), and `build()` validates every pattern and
assembles the regex on each call. If you must build at runtime, build once and
keep the lexer.

| Builder | `.pp3` |
|---|---|
| `addPattern('\d++', 'T_NUM')` | `%token T_NUM \d++` |
| `addPattern('\s++', 'T_WS')->hide()` | `%skip T_WS \s++` |
| `addFragment('DIGIT', '[0-9]')` | `%fragment DIGIT [0-9]` |
| `->enter('string')` / `->exit()` | `-> state(string)` / `-> exit()` |
| `$builder->addLexer('string')->addPattern(...)` | `%token string:T_TEXT ...` |
| `->setChannel('comments')` | `-> channel(comments)` |
| `addEmbeddedLexer('php', ...)` | `%lexer php -> { new \App\PhpLexer() }` |
| `enable(RegexModifier::Caseless)` | `%pragma lexer.pcre.flag Caseless` |
| `disable(RegexModifier::DotAll)` | `%pragma lexer.pcre.disable DotAll` |
| `addCompilerPass($pass)` | `%pragma lexer.check \App\MyPass` |

## Core workflow

```php
use Phplrt\Lexer\Builder\LexerBuilder;
use Phplrt\Source\StringSource;

$builder = new LexerBuilder();
$builder->addValue('**', 'T_POW');           // longer literal first
$builder->addValue('*', 'T_STAR');
$builder->addPattern('\d++', 'T_DIGIT');
$builder->addPattern('\s++')->hide();        // anonymous, hidden

$result = $builder->build();                 // LexerBuilderResult, validated
$lexer = $result->toLexer();                 // Phplrt\Lexer\Lexer

foreach ($lexer->lex(StringSource::createFromString('2 ** 3 * 4')) as $token) {
    echo $token, "\n";
}
```

```
"2" (T_DIGIT)
"**" (T_POW)
"3" (T_DIGIT)
"*" (T_STAR)
"4" (T_DIGIT)
end of input
```

## Declaring tokens

- `addPattern(string $pattern, ?string $name = null): RegexTokenDefinition` - a
  PCRE **body without delimiters or flags**. The `/` delimiter is escaped for you,
  so `addPattern('a/b')` just works. Capture groups end up in
  `$token->captures` (by position; names are not kept).
- `addValue(string $value, ?string $name = null): ValueTokenDefinition` - a
  literal, quoted for you. `addValue('+')` and `addPattern('\+')` mean the same;
  the literal form cannot be mis-escaped.
- The name is optional. Anonymous tokens (`name === null`) cannot be referred to
  by name from a grammar and print as their pattern in messages. Names must be
  unique within one lexer; nested lexers have their own namespace.
- Keep the returned definition objects: `ParserBuilder::addTokenReference($def)`
  and `LexerBuilderResult::findTokenId($def)` accept them, and they never
  mismatch the way a mistyped string does.
- **PHP string escaping comes first.** In single quotes `'\d'` is fine, but a
  literal backslash in the regex needs `'\\\\'` (PHP `\\` -> regex `\\`). Echo
  `$result->pattern` when in doubt.

### Declaration order wins, not length

The compiled pattern is `\G(?|def0|def1|...|catch-all)` and PCRE takes the
first alternative that matches at the current offset. So:

- declare `**` before `*`, `<=` before `<`, `...` before `.`;
- declare keywords before the identifier pattern, **and bound them**:
  `addPattern('if\b', 'T_IF')` - an unbounded `addValue('if')` turns `iffy`
  into `"if" (T_IF)` + `"fy" (T_IDENT)`;
- `addToken($definition)` re-appends an existing definition at the end (it is
  removed first); `removeToken($definition)` drops it. There is no "insert
  before" - build the list in the right order.

Every lexer (and every nested lexer) gets an automatic last alternative
`[^\s]++` on the `Unknown` channel, so unrecognized text becomes an unknown
token instead of an exception. Whitespace is not covered by it: declare a
whitespace token or the lexer throws on the first space it cannot match
(see `phplrt-lexer`).

## Fragments

Name a repeated sub-pattern once and reference it as `(?&NAME)`:

```php
$builder->addFragment('DIGIT', '[0-9]');
$builder->addFragment('EXP', '[eE][+-]?(?&DIGIT)++');
$builder->addPattern('(?&DIGIT)++(?:\.(?&DIGIT)++)?(?&EXP)?', 'T_NUMBER');
// compiled as (?:[0-9])++(?:\.(?:[0-9])++)?(?:[eE][+-]?(?:[0-9])++)?
```

- A fragment is inlined as a non-capturing group at `build()` time and is not a
  token. Declaration order of fragments does not matter.
- Fragments may use other fragments, but not themselves (directly or
  indirectly) - that is a build error.
- A fragment declared on a lexer reaches all its nested lexers; one declared on
  a nested lexer stays there.
- `(?&name)` naming a capture group of the same pattern is left alone (it is a
  PCRE recursion); any other unknown name fails the build.
- `removeFragment($name)` removes one.

## Regex modifiers

Defaults: `Compiled` (`S`), `DotAll` (`s`), `Utf8` (`u`), `Multiline` (`m`).
They apply to the whole pattern of **one** lexer: a nested lexer from
`addLexer()` starts with the defaults again and does not inherit `enable()`
calls.

```php
use Phplrt\Lexer\Builder\Definition\RegexModifier;

$builder->enable(RegexModifier::Caseless);   // "true" also matches "TRUE"
$builder->disable(RegexModifier::DotAll);    // "." stops at newlines
```

- **DotAll is on**: `#.*` swallows the rest of the file, not the rest of the
  line. Use `[^\n]*+` or disable `DotAll`.
- **Multiline is on**: `^`/`$` match at every line start/end; use `\A`/`\z` for
  the start/end of the input.
- **Utf8 is on**: invalid UTF-8 input makes `lex()` throw `PcreErrorException`;
  disable `Utf8` for binary input.
- `Extended` (`x`) allows whitespace and `# comments` inside patterns; each
  definition is terminated so a comment cannot swallow the next alternative.
- Other cases: `Anchored`, `DollarEndOnly`, `Ungreedy`, `Extra`,
  `InfoJChanged`, `NoAutoCapture`, `ExtraCaselessRestrict`.

## `TokenDefinition` API

All mutators return the definition (fluent).

| Call | Effect |
|---|---|
| `hide()` / `setHidden(true)` | channel `Hidden`: matched, not reported by default |
| `show()` / `setHidden(false)` | back to `Default` |
| `setChannel('comments')` | a `UserDefinedChannel`; a built-in name (`'Hidden'`) maps to the enum case; `null` = `Default` |
| `setName('T_X')` / `setAnonymous()` | rename / drop the name |
| `enter('state')` | after this token, reading continues in the named lexer |
| `exit()` | after this token, the nested lexer gives control back |
| `stay()` / `setTransition(null)` | remove the transition |
| `setRegex($regex)` | `RegexTokenDefinition` only (`ValueTokenDefinition::$value` is readonly) |
| `setSource($source, $offset, $length)` | where it was written, for error excerpts |
| `$def->isHidden` | read/write shortcut for the hidden channel |

Which channels the runtime lexer reports is decided when it is created, not
here: `new RuntimeLexerTransformer(skip: [...])` (see `phplrt-lexer`).

## States and embedded lexers

```php
$builder->addValue('"', 'T_QUOTE_OPEN')->enter('string');

$string = $builder->addLexer('string');        // a LexerBuilder of its own
$string->addPattern('\\\\.', 'T_ESCAPE');
$string->addPattern('[^"\\\\]++', 'T_TEXT');
$string->addValue('"', 'T_QUOTE_CLOSE')->exit();
```

The opener becomes a `TokenEmbedding` whose `children` are the tokens of the
nested lexer. `addLexer($name)` returns the same builder for the same name.
`addEmbeddedLexer($name, $lexer)` plugs in any `LexerInterface` (or a
`PhpCodeEmbeddedLexer` holding PHP code, the form a code generator can dump).
Transitions, nesting depth, unreachable states and the PHP-code form:
[references/states.md](references/states.md).

## Building and the result

`build(): LexerBuilderResult` runs compiler passes (normalize, check, ...),
assigns ids, compiles nested lexers, then generates the pattern. The result is
read-only data:

| Property | Content |
|---|---|
| `pattern` | the whole PCRE pattern, e.g. `/\G(?\|(?:(?:\d++)(*MARK:0))\|...)/Ssum` |
| `tokens` | id => `TokenDefinition` (the catch-all included, last) |
| `names` | id => name, named tokens only |
| `channels` | id => channel name, non-`Default` tokens only (catch-all = `Unknown`) |
| `transitions` | id => state name (`enter`) or `null` (`exit`) |
| `subgroups` | id => number of capture groups |
| `lexers` | state name => nested `LexerBuilderResult` or `EmbeddedLexerInterface` |

Ids are positions in the declaration list of that lexer. `findTokenId($def)`
returns a definition's id (or `null`); `array_flip($result->names)` is a
name => id map.

Turning it into a runtime lexer:

```php
use Phplrt\Lexer\Builder\Transformer\RuntimeLexerTransformer;

$lexer = $result->toLexer();                                       // skips Hidden
$verbose = (new RuntimeLexerTransformer(skip: []))->transform($result); // reports all
```

The definitions are shared with the builder, not copied: changing a
definition and calling `build()` again yields an updated result (fragments are
re-expanded from what you wrote, not from the previous build).

## Compile-time checks

`build()` throws `Phplrt\Lexer\Builder\Exception\LexerCompilerException`
(usually its subclass `CompilationFailedException`, with the offending
`$definition`). These are build errors, separate from the runtime lexer
exceptions. The common ones:

| Message starts with | Fix |
|---|---|
| `Token name of ... is not unique` | rename, or merge the two definitions |
| `The ... token definition recognizes the same fragment as ...` | delete the duplicate (`addValue('+')` and `addPattern('\+')` count as the same) |
| `Token definition ... does not make sense, since higher priority /.+/ ... was defined earlier` | move the `.+`/`.*` catch-all to the end, or narrow it |
| `Missing closing parenthesis in ...` (any PCRE message) | fix the regex; it is compiled with the lexer's modifiers |
| `... refers to the "X" fragment, which has not been declared` | `addFragment('X', ...)` or fix the name |
| `... cannot end the reading of a lexer no other lexer calls` | `exit()` only inside a state from `addLexer()` |
| `... is read along with the "x" lexer, which has not been defined` | add `addLexer('x')` / `addEmbeddedLexer('x', ...)` |
| `... is hidden, so it cannot hand the reading over ...` | a transition token must be reported; use a custom channel instead of `hide()` |

Full list, silent behaviours (dropped states, gaps of the greed check), custom
compiler/analysis passes, logging and error excerpts:
[references/validations.md](references/validations.md).

## Gotchas

- First match wins; length never rescues a definition declared too late.
- Keywords need a boundary (`\b`, `(?!\w)`) or they split identifiers.
- `DotAll` and `Multiline` are on; `.*` crosses lines.
- `enable()`/`disable()` do not propagate into states.
- The greed check only recognizes the exact strings `.+` and `.*` followed by
  another **pattern**; `.++`, `.*+`, `(?:.+)` or a later `addValue()` are not
  reported and are simply unreachable.
- A pattern that can match the empty string (`\d*`) builds fine and throws
  `EmptyTokenException` at runtime. Use `+`, not `*`, for a whole token.
- A state's catch-all `[^\s]++` can swallow its closing delimiter when unknown
  text touches it.
- An unreachable state (no `enter()` names it) is dropped silently - even if
  its patterns are invalid. Check the logger output if a state "does nothing".
- `addEmbeddedLexer(..., $instance)` cannot be dumped into a generated parser;
  use `PhpCodeEmbeddedLexer` or `%lexer` in `.pp3` for that.

## Checklist

- [ ] Longer literals and keywords precede what would swallow them; keywords are
      bounded.
- [ ] Whitespace (and comments) are declared, usually hidden.
- [ ] `.` / `^` / `$` behave as intended under `s` and `m`; patterns for line
      formats use `[^\n]` or disable `DotAll`.
- [ ] No pattern can match an empty string.
- [ ] Every `enter('x')` has an `addLexer('x')` or `addEmbeddedLexer('x', ...)`,
      every state has an `exit()` (or is a hand-written lexer that stops itself).
- [ ] `build()` is run once, outside the hot path - or replaced by a generated
      parser from a `.pp3` grammar for production.
