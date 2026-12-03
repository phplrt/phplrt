# Build-time validation, passes and diagnostics

`LexerBuilder::build()` runs a pipeline of compiler passes over the token
definitions, then assigns ids, builds nested lexers and runs analysis passes
that produce the pattern and tables. Every failure is a
`Phplrt\Lexer\Builder\Exception\LexerCompilerException` (extends `\Exception`;
it is a build error, not a `LexerExceptionInterface`). Errors about one
definition are `CompilationFailedException` with `public Definition $definition`.
An unexpected error inside a pass is wrapped as
`An internal error occurs while compiling the lexer: ...`.

## Errors and fixes

Messages print definitions as `/regex/ (NAME)` or `"value" (NAME)`.

**`Token name of /b/ (T_A) is not unique`**
Two definitions of one lexer share a name. Rename one, or turn them into one
pattern (`a|b`). The same name in different states is fine.

**`Token name cannot be empty`**
`addPattern('x', '')`. Pass `null` for an anonymous token.

**`The /\+/ (T_PLUS2) token definition recognizes the same fragment as the "+" (T_PLUS) one declared before it`**
The second definition can never match. Literal-only regexes are compared to
values after unescaping (`\+` equals `+`); other regexes are compared as written.
Delete the later one. Two "never matching" placeholder patterns must also be
spelled differently (`(*FAIL)a`, `(*FAIL)b`).

**`Token definition /\d+/ (T_D) does not make sense, since higher priority /.+/ (T_ANY) was defined earlier`**
A pattern written exactly `.+` or `.*` precedes another pattern. Move it to
the end or make it specific. The check is literal: `.++`, `.*+`, `(?:.+)`,
`[\s\S]+`, or an `addValue()` after the wide pattern are not reported - they are
just never matched. Review order by hand when you use a wide pattern.

**`<PCRE message> in /(abc/ (T_A) token definition`** (e.g. `Missing closing parenthesis`)
The pattern does not compile with the lexer's current modifiers. Some patterns
are only valid with `Utf8` (or only without it); `Extended` changes how spaces
and `#` are read.

**`The /(?&DIGT)++/ (T_N) expression refers to the "DIGT" fragment, which has not been declared`**
Typo or missing `addFragment()`. A fragment declared on a nested lexer is not
visible to its host.

**`The /x(?&A)/ (A) fragment is written of itself`**
A fragment references itself, directly or through others. Fragments are
inlined text, not recursion; for recursive PCRE use a named group inside one
pattern (`\((?<in>[^()]|(?&in))*+\)` is left alone).

**`Token definition "\"" (T_Q) cannot end the reading of a lexer no other lexer calls`**
`exit()` on the outermost lexer. Only states created by `addLexer()` may exit.

**`Token definition "\"" (T_Q) is read along with the "nope" lexer, which has not been defined`**
`enter('nope')` without `addLexer('nope')` / `addEmbeddedLexer('nope', ...)`.

**`Token definition "\"" (T_Q) is hidden, so it cannot hand the reading over to the "s" lexer`**
(or `... so it cannot end the reading`). A token with a transition must be
reported. Drop `hide()`, or put it on a custom channel.

**`Pattern must not be empty`**
An analysis pass produced no pattern (only possible with a custom regex
generator).

At `toLexer()` / `RuntimeLexerTransformer::transform()` time:

- `The lexer "x" cannot be compiled: <parse error>` - the code of a
  `PhpCodeEmbeddedLexer` is not a valid PHP expression;
- `The lexer "x" must be an instance of Phplrt\Contracts\Lexer\LexerInterface, stdClass given`.

## Not errors, but often bugs

- **Unreachable states are dropped** before any check runs, so a broken pattern
  in a state nothing enters is never reported. The logger says
  `Lexer dead is removed, since nothing hands the reading over to it`.
- **Shadowed definitions** (a keyword after the identifier pattern, `*` before
  `**`) are not detected. Test with input that should hit every token.
- **Empty matches** (`\d*`, `a?`) build fine and throw `EmptyTokenException` from
  `lex()` once they match nothing at some offset.
- **The catch-all** `[^\s]++` is added after the checks, so it never conflicts
  with your definitions, and is never reported.

## Error excerpts: `setSource()`

When definitions come from a file of your own (a config, a DSL), record where
each was written and build errors render an excerpt instead of a stack trace:

```php
use Phplrt\Lexer\Builder\Exception\LexerCompilerException;
use Phplrt\Lexer\Builder\LexerBuilder;
use Phplrt\Source\StringSource;

$config = StringSource::createFromString("%token T_A (abc\n");

$builder = new LexerBuilder();
$builder->addPattern('(abc', 'T_A')
    ->setSource($config, 10, 5);            // byte offset and length in $config

try {
    $builder->build();
} catch (LexerCompilerException $e) {
    echo $e, "\n";
}
```

```
error[CompilationFailedException]: Missing closing parenthesis in /(abc/ (T_A) token definition
1 | %token T_A (abc
  |           ^^^^^
2 |
```

`$e->context` is the `SourceReference` (`source`, `offset`, `length`) or `null`.
Rendering is done by `phplrt/exception` (see `phplrt-error-reporting`).

## Logging

`LexerBuilder` is `LoggerAwareInterface`. With a PSR-3 logger, `build()` reports
each pass (`debug`), dropped states, fragment substitutions and table sizes
(`info`). Nested lexers log to the same logger.

```php
use Phplrt\Lexer\Builder\LexerBuilder;
use Psr\Log\AbstractLogger;

$logger = new class extends AbstractLogger {
    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $replace = [];
        foreach ($context as $key => $value) {
            $replace['{' . $key . '}'] = \is_scalar($value) ? (string) $value : \get_debug_type($value);
        }
        echo "[$level] ", \strtr((string) $message, $replace), "\n";
    }
};

$builder = new LexerBuilder();
$builder->setLogger($logger);
$builder->addValue('a', 'T_A');
$builder->addLexer('dead')->addValue('b');
$builder->build();
// [info] Building a lexer out of 1 token(s)
// [debug] Compiler pass ...UnreachableLexerCompilerPass of 0 priority
// [info] Lexer dead is removed, since nothing hands the reading over to it
// ...
// [info] The lexer of 2 token(s) has been built
```

## Custom compiler passes

A compiler pass sees the definitions before ids are assigned and may rewrite or
reject them:

```php
use Phplrt\Lexer\Builder\Compiler\LexerBuildingContext;
use Phplrt\Lexer\Builder\Compiler\LexerCompilerPassInterface;
use Phplrt\Lexer\Builder\Exception\CompilationFailedException;
use Phplrt\Lexer\Builder\Exception\LexerCompilerException;
use Phplrt\Lexer\Builder\LexerBuilder;

final class UppercaseNamesPass implements LexerCompilerPassInterface
{
    public function process(LexerBuildingContext $context): void
    {
        foreach ($context->tokens as $token) {
            if ($token->name !== null && \strtoupper($token->name) !== $token->name) {
                throw new CompilationFailedException($token, \sprintf('Token %s must be named in upper case', $token));
            }
        }
    }
}

$builder = new LexerBuilder();
$builder->addCompilerPass(new UppercaseNamesPass());     // PASS_PRIORITY_CHECK by default
$builder->addPattern('\d+', 'T_digit');

try {
    $builder->build();
} catch (LexerCompilerException $e) {
    echo $e->getMessage(), "\n";   // Token /\d+/ (T_digit) must be named in upper case
}
```

- `LexerBuildingContext` exposes `tokens` (list), `fragments`, `lexers`,
  `flags`, `isEmbedded` and `logger`. A pass only sees the tokens of the
  builder it is registered on: each `addLexer()` state is built by its own
  builder with the default passes, so register a custom pass on every state
  that needs it.
- Priorities (lower runs first; equal priorities run in registration order):
  `LexerBuilder::PASS_PRIORITY_NORMALIZE` (0), `PASS_PRIORITY_CHECK` (100,
  default), `PASS_PRIORITY_OPTIMIZE` (200), `PASS_PRIORITY_CHECK_AFTER_OPTIMIZE` (300).
- `removeCompilerPass(SomePass::class)` removes a built-in or registered pass
  by class, e.g. `RegexExcessiveGreedLexerCompilerPass` when a deliberately
  wide pattern comes first. `$builder->compilerPasses` lists what is
  registered.
- In `.pp3` the same is `%pragma lexer.check \App\UppercaseNamesPass` (also
  `lexer.pass`, `lexer.optimize`, `lexer.complete` for the other priorities).

## Analysis passes and the regex generator

Analysis passes (`LexerAnalysisPassInterface::process(LexerResultContext)`) run
after ids are assigned and fill `names`, `channels`, `transitions`,
`subgroups` and `pattern`; register extra ones with `addAnalysisPass()`. The
pattern comes from `RegexConstructionLexerAnalysisPass`, whose
`RegexGeneratorInterface` (default `MarkersRegexGenerator`, one `(*MARK:id)`
per alternative) can be replaced by adding another
`new RegexConstructionLexerAnalysisPass($generator)`. The runtime `Lexer` reads
the token id from `MARK`, so a replacement generator must keep emitting marks.
