# States, transitions and embedded lexers

A state is a lexer of its own that one token hands reading over to. Use one
when a region has different lexical rules: string literals with escapes,
comments, template text, an embedded language. Do not use one for things the
grammar can express with the same tokens (parentheses, blocks) - that belongs
in parser rules.

What the runtime produces (`TokenEmbedding`, `children`, sizes) is in the
`phplrt-lexer` skill; this file is about declaring it.

## Transitions

A transition is attached to a token definition and applies **after** that token
is read, so the token itself always belongs to the lexer that read it.

| Call | `Transition` | Meaning |
|---|---|---|
| `->enter('name')` | `Transition::enter('name')` | continue in the lexer `name`; the token becomes a `TokenEmbedding` |
| `->exit()` | `Transition::exit()` | stop this nested lexer; the host resumes after this token |
| `->stay()` | `null` | no transition |

`setTransition(?Transition)` sets one directly; `$definition->transition` reads
it (`->type` is a `TransitionType` case, `->lexer` the target name).

Reading is strictly nested: `enter` goes one level down, `exit` comes one level
back. There is no jump from one state straight into a sibling; a state that
needs another state declares it with its own `addLexer()`.

## Builder-made states: `addLexer()`

```php
use Phplrt\Lexer\Builder\LexerBuilder;
use Phplrt\Lexer\Token\TokenEmbedding;
use Phplrt\Source\StringSource;

$builder = new LexerBuilder();
$builder->addValue('<', 'T_TAG_OPEN')->enter('tag');
$builder->addPattern('[^<]++', 'T_TEXT');

$tag = $builder->addLexer('tag');
$tag->addPattern('[a-z]++', 'T_NAME');
$tag->addValue('>', 'T_TAG_CLOSE')->exit();
$tag->addValue('{', 'T_EXPR_OPEN')->enter('expr');   // a state inside a state
$tag->addPattern('\s++')->hide();

$expr = $tag->addLexer('expr');
$expr->addPattern('\d++', 'T_NUM');
$expr->addValue('}', 'T_EXPR_CLOSE')->exit();

$dump = static function (iterable $tokens, string $indent = '') use (&$dump): void {
    foreach ($tokens as $token) {
        echo $indent, $token, "\n";
        if ($token instanceof TokenEmbedding) {
            $dump($token->children, $indent . '    ');
        }
    }
};
$dump($builder->build()->toLexer()->lex(StringSource::createFromString('hi <b {42}> there')));
```

```
"hi " (T_TEXT)
"<" (T_TAG_OPEN)
    "b" (T_NAME)
    "{" (T_EXPR_OPEN)
        "42" (T_NUM)
        "}" (T_EXPR_CLOSE)
    ">" (T_TAG_CLOSE)
" there" (T_TEXT)
end of input
```

Rules:

- `addLexer($name)` creates the nested builder, or returns the existing one for
  that name. It is a full `LexerBuilder`: tokens, fragments, modifiers, states.
- **Names and ids are per lexer.** `T_QUOTE` may exist both outside and inside a
  state; ids restart at 0 in every lexer.
- **Modifiers are per lexer.** A state starts with the defaults (`S s u m`);
  `enable()` on the host does not reach it.
- **Fragments flow down.** Fragments of the host are visible in its states; a
  state's own fragments stay in it.
- **Every state has its own catch-all** `[^\s]++` on the `Unknown` channel and
  needs its own whitespace definition if whitespace can appear inside.
- **`exit()` is only valid in a state.** On the outermost lexer it fails the
  build ("cannot end the reading of a lexer no other lexer calls").
- **A transition token cannot be hidden** - it must reach the stream to carry
  the embedding. Use `setChannel('something')` if it must stay out of the
  grammar.
- A state nothing `enter()`s is dropped before validation (logged at `info`).
  `removeLexer($name)` removes one explicitly.
- An unterminated state reads to the end of the input; no build or runtime
  error is raised for it.

## Hand-written lexers: `addEmbeddedLexer()`

```php
public function addEmbeddedLexer(string $name, EmbeddedLexerInterface|LexerInterface $lexer): EmbeddedLexerInterface
```

- A `LexerInterface` **instance** is wrapped in `RuntimeEmbeddedLexer`. It can
  run, but a code generator cannot write an object into a PHP file.
- `new PhpCodeEmbeddedLexer('new \App\Lexer\HeredocLexer()')` holds a PHP
  **expression** instead. `RuntimeLexerTransformer` evaluates it (`eval`) when
  the runtime lexer is created; a generated parser writes it into its
  constructor. A syntax error or a value that is not a `LexerInterface` throws
  `LexerCompilerException` at that point. This is the builder form of
  `%lexer name -> { ... }` in `.pp3`.

```php
use Phplrt\Lexer\Builder\Definition\Lexer\PhpCodeEmbeddedLexer;

$builder->addValue('<<<', 'T_HEREDOC')->enter('heredoc');
$builder->addEmbeddedLexer('heredoc', new PhpCodeEmbeddedLexer('new \App\Lexer\HeredocLexer()'));
```

A hand-written nested lexer needs no `exit` token: it reads from the offset
after the opener and stops by returning its `EndOfInputToken` at the offset where
the host should resume. Writing one (contract, heredoc and indentation examples)
is covered in the `phplrt-lexer` skill (`references/custom-lexer.md`).

## Referring to states from a parser

The parser only sees the opening token. With `phplrt-parser-builder`, refer to
the opener's `TokenDefinition` (`addTokenReference($openDefinition)`); the
reducer receives the `TokenEmbedding` and walks `children` by name. Inner token
names are not visible to the outer grammar.
