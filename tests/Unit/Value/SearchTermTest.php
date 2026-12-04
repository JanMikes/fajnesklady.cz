<?php

declare(strict_types=1);

namespace App\Tests\Unit\Value;

use App\Value\SearchTerm;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SearchTermTest extends TestCase
{
    public function testFoldsCaseAndCzechDiacritics(): void
    {
        $this->assertSame('prilis zlutoucky kun upel dabelske ody', SearchTerm::fold('Příliš ŽLUŤOUČKÝ kůň úpěl ďábelské ódy'));
    }

    public function testSplitsIntoUniqueFoldedTokens(): void
    {
        $term = SearchTerm::fromInput("  Jan   NOVÁK\tjan ");

        $this->assertNotNull($term);
        $this->assertSame('Jan NOVÁK jan', $term->raw);
        $this->assertSame('jan novak', $term->folded);
        $this->assertSame(['jan', 'novak'], $term->tokens);
    }

    public function testEscapesLikeWildcards(): void
    {
        $term = SearchTerm::fromInput('50%_off\\x');

        $this->assertNotNull($term);
        $this->assertSame(['50\\%\\_off\\\\x'], $term->tokens);
    }

    public function testStripsLeadingPlusOfPhoneNumbers(): void
    {
        $term = SearchTerm::fromInput('+420777123456');

        $this->assertNotNull($term);
        $this->assertSame(['420777123456'], $term->tokens);
    }

    public function testCapsTokenCountAndLength(): void
    {
        $term = SearchTerm::fromInput('a1 b2 c3 d4 e5 f6 g7');
        $this->assertNotNull($term);
        $this->assertCount(5, $term->tokens);

        $long = SearchTerm::fromInput(str_repeat('x', 500));
        $this->assertNotNull($long);
        $this->assertSame(SearchTerm::MAX_LENGTH, mb_strlen($long->raw));
    }

    #[DataProvider('tooShortProvider')]
    public function testRejectsTooShortInput(string $input): void
    {
        $this->assertNull(SearchTerm::fromInput($input));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function tooShortProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace' => ['   '];
        yield 'single char' => ['a'];
        yield 'single char padded' => ['  b '];
    }

    public function testSqlFoldUsesTheSameCharacterMap(): void
    {
        $sql = SearchTerm::sqlFold('u.last_name');

        $this->assertStringStartsWith("translate(lower(u.last_name), '", $sql);
        // Every character the PHP fold maps must be mapped in SQL too.
        foreach (mb_str_split('áčďéěíňóřšťúůýž') as $char) {
            $this->assertStringContainsString($char, $sql);
        }
    }

    #[DataProvider('idKeyProvider')]
    public function testRecognisesIdentifiers(string $input, ?string $expectedIdKey): void
    {
        $term = SearchTerm::fromInput($input);

        $this->assertNotNull($term);
        $this->assertSame($expectedIdKey, $term->idKey);
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function idKeyProvider(): iterable
    {
        yield 'order number' => ['01A090D2', '01a090d2'];
        yield 'hash prefix' => ['#01a090d2', '01a090d2'];
        yield 'czech number prefix' => ['Č. 01A090D2', '01a090d2'];
        yield 'dashed prefix' => ['01a090d2-cae8', '01a090d2cae8'];
        yield 'full uuid' => ['01a090d2-cae8-7aa1-bef3-1408d03ab955', '01a090d2cae87aa1bef31408d03ab955'];
        yield 'pasted url' => ['https://fajnesklady.cz/portal/admin/orders/01A090D2-CAE8-7AA1-BEF3-1408D03AB955?tab=1', '01a090d2cae87aa1bef31408d03ab955'];
        yield 'too short' => ['01a09', null];
        yield 'hex-only word' => ['facade', null];
        yield 'name' => ['Novák', null];
    }

    public function testPastedUrlSearchesOnlyTheUuid(): void
    {
        $term = SearchTerm::fromInput('http://localhost/portal/landlord/orders/01a090d2-cae8-7aa1-bef3-1408d03ab955');

        $this->assertNotNull($term);
        $this->assertSame(['01a090d2cae87aa1bef31408d03ab955'], $term->tokens);
    }

    #[DataProvider('digitsProvider')]
    public function testJoinsDigitsOfSeparatedNumbers(string $input, ?string $expected): void
    {
        $term = SearchTerm::fromInput($input);

        $this->assertNotNull($term);
        $this->assertSame($expected, $term->digits);
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function digitsProvider(): iterable
    {
        yield 'spaced phone' => ['777 123 456', '777123456'];
        yield 'international phone' => ['+420 777-123-456', '420777123456'];
        yield 'plain number needs no joining' => ['7800000001', null];
        yield 'text' => ['jan 24', null];
        yield 'too few digits' => ['1 2', null];
    }

    public function testIgnoresLabelsTypedInFrontOfIdentifiers(): void
    {
        $this->assertSame(['01a090d2', 'x2'], SearchTerm::fromInput('#01A090D2 X2')?->tokens);
        $this->assertSame(['01a090d2'], SearchTerm::fromInput('Č. 01A090D2')?->tokens);
        $vs = SearchTerm::fromInput('VS 7800000001');
        $this->assertNotNull($vs);
        $this->assertSame(['7800000001'], $vs->tokens);
        $this->assertSame('7800000001', $vs->folded);
        $this->assertSame(['24'], SearchTerm::fromInput('jednotka 24')?->tokens);
    }

    #[DataProvider('amountProvider')]
    public function testReadsAmounts(string $input, ?int $expected): void
    {
        $this->assertSame($expected, SearchTerm::fromInput($input)?->amountInHaler);
    }

    /**
     * @return iterable<string, array{string, int|null}>
     */
    public static function amountProvider(): iterable
    {
        yield 'plain' => ['1200', 120000];
        yield 'thousands space' => ['1 200', 120000];
        yield 'currency' => ['1 200 Kč', 120000];
        yield 'decimals' => ['1 200,50', 120050];
        yield 'one decimal' => ['99.5', 9950];
        yield 'text' => ['novák', null];
        yield 'order number' => ['01A090D2', null];
    }
}
