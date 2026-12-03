<?php

declare(strict_types=1);

namespace Phplrt\Compiler\Tests;

use Phplrt\Compiler\Compiler;
use Phplrt\Parser\Parser;
use Phplrt\Source\StringSource;
use Testo\Assert;
use Testo\Filter\Group;
use Testo\Test;

#[Group('phplrt/compiler')]
#[Test]
final class PP3StateTest extends TestCase
{
    private const STRINGS = <<<'PP3'
        %skip         T_WHITESPACE   \s++
        %token        T_QUOTE_OPEN   "        -> state(string)
        %token string:T_TEXT         [^"]++
        %token string:T_QUOTE_CLOSE  "        -> exit()

        Strings -> { return \count($children); }
          : <T_QUOTE_OPEN>*
          ;
        PP3;

    public function testTerminatedStateIsRead(): void
    {
        $parser = self::compile(self::STRINGS);

        Assert::same($parser->parse(StringSource::createFromString('"a" "b"')), 2);
    }

    public function testUnterminatedStateRunsIntoTheEnd(): void
    {
        $parser = self::compile(self::STRINGS);

        Assert::same($parser->parse(StringSource::createFromString('"a" "b')), 2);
    }

    public function testStateWithoutExitMayRunIntoTheEnd(): void
    {
        $parser = self::compile(<<<'PP3'
            %token      T_NAME  [a-z]++
            %token      T_REST  \#      -> state(rest)
            %token rest:T_TEXT  .++

            Root -> { return $children[1]->children[0]->value; }
              : <T_NAME> <T_REST>
              ;
            PP3);

        Assert::same($parser->parse(StringSource::createFromString('a#text')), 'text');
    }

    private static function compile(string $grammar): Parser
    {
        return (new Compiler())
            ->load(StringSource::createFromString($grammar))
            ->getParser();
    }
}
