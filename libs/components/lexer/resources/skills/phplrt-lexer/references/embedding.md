# Nested lexers at runtime: `TokenEmbedding`

How the tokens of a nested lexer reach you. Declaring the states themselves is
`phplrt-lexer-builder` (`enter()` / `exit()` / `addLexer()`) or `pp3-grammar`
(`-> state(x)`, `-> exit()`, `%lexer`).

## How reading is handed over

1. The host lexer reads a token whose definition has a transition (`enter`).
   That token always belongs to the host.
2. Reading continues in the nested lexer, starting right after that token.
3. A builder-made nested lexer stops right after a token marked `exit`; a
   hand-written one stops wherever it returns its `EndOfInputToken`.
4. The host replaces the opening token with a `TokenEmbedding` carrying
   everything the nested lexer reported, and resumes at the offset where the
   nested lexer stopped.

A nested lexer can itself enter further lexers, so embeddings nest to any depth;
each level only knows the lexers it declares.

## Anatomy

```php
use Phplrt\Lexer\Builder\LexerBuilder;
use Phplrt\Lexer\Token\TokenEmbedding;
use Phplrt\Source\StringSource;

$builder = new LexerBuilder();
$builder->addPattern('\d++', 'T_DIGIT');
$builder->addValue('"', 'T_QUOTE_OPEN')->enter('string');
$builder->addPattern('\s++')->hide();

$string = $builder->addLexer('string');
$string->addPattern('\\\\.', 'T_ESCAPE');            // a backslash and any character
$string->addPattern('[^"\\\\]++', 'T_TEXT');
$string->addValue('"', 'T_QUOTE_CLOSE')->exit();

$lexer = $builder->build()->toLexer();
$source = StringSource::createFromString('1 "he\"llo" 2');

foreach ($lexer->lex($source) as $token) {
    echo $token, ' @', $token->offset, ' size=', $token->size, "\n";

    if ($token instanceof TokenEmbedding) {
        foreach ($token as $child) {
            echo '    ', $child->name, ' ', \var_export($child->value, true), ' id=', $child->id, "\n";
        }
        // The whole region, opener included:
        echo '    whole: ', \substr($source->content, $token->offset, $token->size), "\n";
    }
}
```

```
"1" (T_DIGIT) @0 size=1
"\"" (T_QUOTE_OPEN) @2 size=9
    T_TEXT 'he' id=1
    T_ESCAPE '\\"' id=0
    T_TEXT 'llo' id=1
    T_QUOTE_CLOSE '"' id=2
    whole: "he\"llo"
"2" (T_DIGIT) @12 size=1
end of input @13 size=0
```

- `value` is only the opener (`"`); `size` (9) spans the whole string.
- Children ids are the nested lexer's own: `T_ESCAPE` is `0`, the same id as
  the outer `T_DIGIT`. Match children by `name`.
- The closing token (`T_QUOTE_CLOSE`) is a child; the nested lexer's own
  end-of-input token is not.
- `TokenEmbedding` is `Countable`, `IteratorAggregate` and read-only
  `ArrayAccess`: `count($token)`, `foreach ($token as $child)`, `$token[0]`
  (an absent index throws `\OutOfRangeException`; writing throws `\LogicException`).
- Captures of the opener's pattern are kept on the embedding (`$token->captures`).

## What ends up in `children`

- Tokens on a skipped channel are not there. With the default skip list,
  hidden whitespace declared inside the state is gone; a lexer built with
  `new RuntimeLexerTransformer(skip: [])` keeps it, at every level.
- The host applies its skip list to a hand-written nested lexer's tokens as
  well, so it does not matter whether that lexer filters them itself.
- Unknown input inside the state becomes an unknown child token (catch-all
  `[^\s]++` of the nested lexer) and reading continues inside the state.

## Unterminated regions

If the input ends before the `exit` token, the embedding simply spans to the end
of the source and the stream ends normally:

```
"\"" (T_QUOTE_OPEN) size=4      <- input: "abc
end of input
```

No exception is raised by the lexer. If the closing token is required, the
grammar or the reducer has to check that the last child is the closing one.

The nested lexer's catch-all can also eat the closer: in a state declaring
only `a` and `>`, the input `<A>` produces the single unknown child `"A>"`
and the state never exits. Give the state a definition for every kind of
content, or make the closing token impossible to glue to unknown text.

## Reading embeddings in a parser

The parser sees only the opener, so the grammar refers to it (`<T_QUOTE_OPEN>`
in `.pp3`, the opener's `TokenDefinition` in `ParserBuilder`) and the reducer
for that terminal receives the `TokenEmbedding` and walks `children`. To parse
the inner region with a grammar of its own, hand its text (or the same source
plus offset) to a second parser from the reducer. Reducer shapes:
`phplrt-parser`.
