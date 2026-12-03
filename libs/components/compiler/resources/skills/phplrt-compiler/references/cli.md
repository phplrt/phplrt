# `vendor/bin/phplrt` reference

The binary ships with `phplrt/compiler` (and `phplrt/phplrt`). It is a symfony/console application with two working commands; `completion`, `help` and `list` are the console's own. `php vendor/bin/phplrt help <command>` is the authoritative option list - re-check it if anything below looks off.

## `check` (alias `validate`)

```
check [-v|-vv|-vvv] <grammar>
```

Loads the grammar and every `%include`, compiles lexer and parser in memory, writes nothing.

```
$ php vendor/bin/phplrt check resources/grammar.pp3
Checking /app/resources/grammar.pp3 grammar
Loaded 2 grammar files:
  - /app/resources/grammar/literals.pp3
  - /app/resources/grammar.pp3

[OK] grammar is valid
```

- The list contains files that **declared at least one rule**; an include that only declares tokens is read but not listed.
- Exit `0` valid, `1` invalid.
- The path is resolved with `realpath()` when possible, so the printed path is absolute.

### `-v`: statistics

```
[OK] grammar is valid

 Reducers:  2
 Lookahead: 5 / 1
 Kept:      2
 Inlined:   1
 Channels:  2
 Subgroups: 0
 PCRE:      100 bytes

 Rules:
   Loaded: 7
   After:  6

 Entrypoints:          <- only if the grammar has #kept rules
   Pair = 1

 Tokens:
   Loaded: 3
   After:  4
```

| Line | Counts | Read it as |
|---|---|---|
| `Reducers` | rules carrying a `-> { ... }` reducer that survived compilation | Fewer than you wrote = some rules were dropped as unreachable (wrong root?). |
| `Lookahead A / B` | A = entries in the start-prediction table; B = rules that may match empty input (no prediction possible) | Higher A / lower B is better. |
| `Kept` | rules traced at runtime | Less is better. |
| `Inlined` | optional elements and negative predicates of sequences read in place | More is better. |
| `Channels` | tokens on a non-default channel: `%skip` (Hidden), custom `channel(x)`, the catch-all (Unknown) | Informational. |
| `Subgroups` | tokens whose pattern captures groups | Less is better; use `(?:...)` unless you read `captures`. |
| `PCRE` | bytes of the single compiled lexer regex | Informational; watch for sudden growth. |
| `Rules Loaded / After` | rule nodes created from the grammar / left after optimization | Normal: a moderate drop. Alarm: collapse to ~1. |
| `Entrypoints` | `#kept` rules and their ids; they become class constants | Each costs optimizations. |
| `Tokens Loaded / After` | declared / compiled | `After` is one higher: the catch-all that turns unrecognized input into an `Unknown` token. |

The wrong-root symptom, reproduced: `root.pp3` starts with `%include g/literals` whose file declares `Number`; `Sum` is declared below:

```
 Reducers:  1          Rules: Loaded 7 / After 1
```

After adding `%pragma root Sum`:

```
 Reducers:  2          Rules: Loaded 8 / After 6
```

The grammar was "valid" both times. Parsing starts at the first declared rule unless `%pragma root` says otherwise, and with `%include` the first rule may come from another file.

### `-vv`: explanations and log

Each number gets a grey `// ...` explanation line, and the compiler's PSR-3 info log is printed (`Reading the ... grammar`, `RuleReferenceResolutionParserCompilerPass has left 5 rule(s) of 7`, `Start prediction is known for 6 rule(s)...`). `-vvv` adds debug entries (already-read includes, per-rule ids).

## `compile`

```
compile [-c|--class [CLASS]] [--namespace [NAMESPACE]] [-u|--use [USE]]...
        [--php [PHP]] [--readonly|--no-readonly] [--abstract] [--final]
        [--] <grammar> <output>
```

| Option | Effect | API equivalent |
|---|---|---|
| `-c`, `--class` | Declare a named class (bare name, no `\`). Omitted: the file `return`s an anonymous parser. | `withClassName()` |
| `--namespace` | Namespace of the class (written verbatim). | `withNamespaceName()` |
| `-u`, `--use` | `use` import, repeatable. No alias syntax. | `withClassImport($class, as: ...)` |
| `--php` | Target syntax level, `8.1`...`8.6`. Default: PHP running the command. | `withTargetPhpVersion()` |
| `--no-readonly` | No `readonly` keyword / `@readonly` annotation. `--readonly` is the default. | `withReadonly(false)` |
| `--abstract` / `--final` | Class modifier; needs `--class`; not both. | `withClassModifier()` |

```
$ php vendor/bin/phplrt compile resources/grammar.pp3 src/Parser/SumParser.php \
      --class SumParser --namespace 'App\Parser' --php 8.1
Loading /app/resources/grammar.pp3 grammar
 [OK] Generated into src/Parser/SumParser.php
```

- Both arguments are required; missing output directories are created.
- `-vv` prints the compilation log, including the bytes written; `-vvv` also the effective options (namespace, class, target, modifier).
- Same file twice from the same grammar, compiler version and options = byte-identical output (safe for `git diff --exit-code`).

Anonymous output is loaded with `require`:

```php
$parser = require __DIR__ . '/build/parser.php';
```

Use a named class for anything autoloaded.

## Errors on the command line

```
Checking /app/undef.pp3 grammar
Loaded 1 grammar files:
  - /app/undef.pp3

In RuleReferenceResolutionParserCompilerPass.php line 114:

  Rule Sum = Number refers to the rule named "Number", which has not been defined
```

The CLI shows the message only: no grammar file, line or excerpt. With `-v` it adds the exception class and the PHP stack trace (of the compiler, not of your grammar). To see *where in the grammar*, load it from PHP and print the exception - see [errors.md](errors.md).

Option misuse is reported the same way, with exit `1`:

- `--abstract` without `--class`: `An anonymous parser cannot be declared as abstract`
- `--abstract --final`: `The [abstract] and [final] options cannot be used together`
- `--class 'App\X'`: `The parser cannot be declared as "App\X", which is not a valid class name`
- `--php 7.4`: `The target PHP major version must be >= 8, "7" given`

`--php 8.0` is **not** rejected - it silently targets the newest version. Pass a supported version.

## Many grammars in one job

```bash
# WRONG - find exits 0 even when a check fails
find resources -name '*.pp3' -exec php vendor/bin/phplrt check {} \;

# right - xargs exits non-zero if any invocation fails
find resources -name '*.pp3' -print0 | xargs -0 -n1 php vendor/bin/phplrt check
```

Only check root grammars this way; an included fragment checked on its own may legitimately fail (it refers to rules declared elsewhere).

## Shell completion

```bash
php vendor/bin/phplrt completion bash > /etc/bash_completion.d/phplrt   # also zsh, fish
```
