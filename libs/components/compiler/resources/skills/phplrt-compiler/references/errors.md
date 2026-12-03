# Compiler errors: where they come from and how to fix them

## See the grammar location

The CLI prints the message only. Every error below that concerns the grammar also knows *where* in the grammar it happened, and its string form renders it:

```php
<?php
require __DIR__ . '/vendor/autoload.php';

use Phplrt\Compiler\Compiler;
use Phplrt\Source\FileSource;

try {
    (new Compiler())
        ->load(FileSource::createFromPathname($argv[1]))
        ->build();
} catch (\Throwable $e) {
    echo $e, "\n";   // error[Class]: message + --> file:line:col + excerpt
    exit(1);
}
```

```
error[UnsupportedPragmaException]: Unrecognized pragma "unknown"
 --> /app/pragma.pp3:2:1
1 | %token T_A a
2 | %pragma unknown value
  | ^^^^^^^^^^^^^^^^^^^^^
3 | A : <T_A> ;
```

For custom rendering (colors, compact format) use `Phplrt\Exception\ErrorPrinter` - see `phplrt-error-reporting`. Use `->build()` to stop before generation; use `->generate()` and cast to string to include the generation checks.

## Exception families

They do not share one base class, so catch `\Throwable` around a compile step, or the specific families:

| Family | Base | Thrown when |
|---|---|---|
| Grammar syntax | `Phplrt\Parser\Exception\UnexpectedTokenException` (a `Phplrt\Contracts\Parser\Exception\RuntimeExceptionInterface`) | the grammar file itself cannot be parsed |
| Loading / semantics | `Phplrt\Compiler\Exception\CompilerRuntimeException` (extends `CompilerException`) - carries `$source`, `$offset`, `$length` | unknown pragma/annotation/action, missing include, empty pattern, unsupported state transition, `.pp` file |
| Parser building | `Phplrt\Parser\Builder\Exception\ParserCompilerException` | undefined rule, left recursion, other parser-pass failures |
| Lexer building | `Phplrt\Lexer\Builder\Exception\LexerCompilerException` and friends | invalid regex, shadowed/duplicate tokens, hidden token entering a state, undefined fragment |
| Generation | `Phplrt\Compiler\Exception\GeneratorException` (extends `CompilerException`) | something that compiles cannot be written as code, bad class name/modifier, file not writable |
| Source | `Phplrt\Contracts\Source\Exception\SourceExceptionInterface` | grammar file not readable |

## Common messages

### `Syntax error, unexpected "X" (T_...), Y expected`

The grammar text does not follow the format. Frequent causes:

- Several declarations on one line - a `%token` declaration runs to the end of the line.
- `.pp2` syntax in a `.pp3` file: `-> string` after a token (PP3: `-> state(string)` / `-> exit()`), `::=` or `=` as rule separator (PP3: `:`), `-> \App\Node` class reducer (PP3: `-> { return new \App\Node($ctx, $children); }`). See `pp2-grammar`.
- A literal space inside a token pattern - write `\x20` or `\s`.
- A missing `>` / `)` / `::`.

### `Rule A refers to the rule named "B", which has not been defined`

Typo, missing `%include`, or the rule lives in a file never loaded. `Name()` with parentheses is a rule reference; `<T_NAME>` / `::T_NAME::` are token references.

### `Rule A = ... is left recursive: A -> (...) -> A`

PEG parsers cannot handle left recursion. Rewrite `Expr : Expr() "+" Term() | Term() ;` as `Expr : Term() ("+" Term())* ;` and build the tree in the reducer.

### `The /x/ token definition recognizes the same fragment as the /x/ (T_X) one declared before it`

Two tokens with the same pattern; the later one could never match. Usually an inline token (`","` in a rule) duplicating a declared token (`%token T_COMMA ,`). Reference the declared token (`::T_COMMA::`) or remove the declaration.

### `Missing terminating ] ... in /[a/ (T_A) token definition`

Invalid PCRE in a token. Patterns are written without delimiters.

### `Token definition /.../ (T_X) is hidden, so it cannot hand the reading over to the "s" lexer`

A `%skip` (Hidden) token cannot enter a state. Declare it as `%token T_X ... -> channel(comments), state(s)`; a custom channel is stepped over by the parser unless a rule names it (`pp3-grammar`).

### `Unrecognized pragma "x"` / `Unrecognized PCRE modifier ...` / `The class "X" given to the "%pragma parser.check" does not exist`

Only the documented pragmas exist; `.pp2` accepts `root` only. Compiler-pass classes must exist, be autoloadable at compile time, be constructible with no arguments, and implement the right pass interface.

### `X: failed to open stream: No such file or directory` (`GrammarNotFoundException`)

`%include` paths are relative to the including file. The extension may be omitted (every known format is tried). An error *inside* an included file is reported with the include chain.

### `Grammar files written in the "pp" format are not supported`

`.pp` (Hoa format) is not read at all. Rewrite in `.pp3`.

### `The parser cannot declare the "X" constant for both the token and the rule named so`

A `#X` kept rule and a token named `X` would both become class constants. Rename one (convention: tokens `T_UPPER`, rules `PascalCase`).

### `The rule #N is reduced by ...CallableReducer, while only a ...PhpCodeReducer can be generated`

A PHP closure was attached through `$compiler->parser` (the builder). It works with `getParser()` but has no source code to generate. Write the reducer in the grammar.

### `The fragment "x" is read by ...RuntimeEmbeddedLexer, while only a ... can be generated`

A lexer object was attached through `$compiler->lexer->addEmbeddedLexer()`. In the grammar, use `%lexer x -> { new \App\MyLexer() }` instead, which is generated as code.

### `An anonymous parser cannot be declared as abstract|final` / `... is not a valid class name`

Give a bare class name (`withClassName('Foo')`, namespace separately).

### `The target PHP major version must be >= 8, "7" given`

`--php` / `TargetPhpVersion::fromString()` only knows 8.x. Note that `8.0` and unknown minors are accepted and mean the newest target.

### `The directory "..." cannot be created` / `The file "..." cannot be written`

`save()` failed - permissions or a file in place of a directory.

### Runtime: `Using $this when not in object context`

A reducer uses `$this` but the parser came from `getParser()`. `$this` reducers work only in a generated class (where `$this` is the parser instance). Generate, or keep `$this` out of grammars read at runtime.

### Runtime: `Undefined variable $file` / `$state` (warnings)

Reducer variables that do not exist in 4.x. Available: `$ctx`, `$children`, and the shortcuts `$source`, `$content`, `$begin`/`$offset`, `$length`, `$end`, `$rule` (`int`). See `pp3-grammar`.
