<?php

declare(strict_types=1);

namespace Notebook\Tests;

use Notebook\Input;
use Notebook\ValidationFailed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InputTest extends TestCase
{
    private const ID_A = '0b8f4f2e-6c1a-4d3b-9e8f-1a2b3c4d5e6f';
    private const ID_B = '7c9e6679-7425-40de-944b-e07fc1f90ae7';

    public function testLimits(): void
    {
        $this->assertSame(255, Input::MAX_NAME_LENGTH);
        $this->assertSame(1000, Input::MAX_BULK_ITEMS);
    }

    public function testTextMissingKeyIsEmptyString(): void
    {
        $this->assertSame('', Input::text([], 'name'));
    }

    public function testTextReturnsStringUnchangedWithoutMaxLength(): void
    {
        $this->assertSame('  padded  ', Input::text(['body' => '  padded  '], 'body'));
    }

    public function testTextTrimsWhenMaxLengthGiven(): void
    {
        $this->assertSame('Notes', Input::text(['name' => '  Notes  '], 'name', 255));
    }

    public function testTextAcceptsExactlyMaxLengthCharactersMeasuredInCodepoints(): void
    {
        $this->assertSame(str_repeat('é', 255), Input::text(['name' => str_repeat('é', 255)], 'name', 255));
    }

    public function testTextRejectsTooLongAfterTrim(): void
    {
        $this->expectException(ValidationFailed::class);
        $this->expectExceptionMessage('name must be at most 255 characters');
        Input::text(['name' => str_repeat('a', 256)], 'name', 255);
    }

    public function testTextTrimsBeforeLengthCheck(): void
    {
        $this->assertSame(str_repeat('a', 255), Input::text(['name' => '  ' . str_repeat('a', 255) . '  '], 'name', 255));
    }

    /** @return iterable<string, array{mixed}> */
    public static function nonStringProvider(): iterable
    {
        yield 'null' => [null];
        yield 'int' => [42];
        yield 'bool' => [true];
        yield 'array' => [['a']];
    }

    #[DataProvider('nonStringProvider')]
    public function testTextRejectsNonStringValues(mixed $value): void
    {
        $this->expectException(ValidationFailed::class);
        $this->expectExceptionMessage('name must be a string');
        Input::text(['name' => $value], 'name');
    }

    public function testTextRejectsNonStringWithMaxLength(): void
    {
        $this->expectException(ValidationFailed::class);
        Input::text(['name' => 5], 'name', 255);
    }

    public function testUuidMissingOrNullOrEmptyIsNull(): void
    {
        $this->assertNull(Input::uuid([], 'parent'));
        $this->assertNull(Input::uuid(['parent' => null], 'parent'));
        $this->assertNull(Input::uuid(['parent' => ''], 'parent'));
    }

    public function testUuidLowercasesValidId(): void
    {
        $this->assertSame(strtolower(self::ID_A), Input::uuid(['parent' => strtoupper(self::ID_A)], 'parent'));
    }

    public function testUuidKeepsLowercaseValidId(): void
    {
        $this->assertSame(self::ID_B, Input::uuid(['parent' => self::ID_B], 'parent'));
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidUuidProvider(): iterable
    {
        yield 'not a uuid' => ['not-a-uuid'];
        yield 'too short' => ['0b8f4f2e-6c1a-4d3b-9e8f-1a2b3c4d5e6'];
        yield 'int' => [12345];
        yield 'array' => [[self::ID_A]];
        yield 'bool true' => [true];
    }

    #[DataProvider('invalidUuidProvider')]
    public function testUuidRejectsInvalidValues(mixed $value): void
    {
        $this->expectException(ValidationFailed::class);
        $this->expectExceptionMessage('parent must be a valid id');
        Input::uuid(['parent' => $value], 'parent');
    }

    public function testItemsReturnsFolderAndNoteIdsLowercasedAndDeduplicated(): void
    {
        [$folders, $notes] = Input::items([
            'items' => [
                ['type' => 'folder', 'id' => strtoupper(self::ID_A)],
                ['type' => 'folder', 'id' => self::ID_A],
                ['type' => 'note', 'id' => strtoupper(self::ID_B)],
                ['type' => 'note', 'id' => self::ID_B],
            ],
        ]);

        $this->assertSame([self::ID_A], $folders);
        $this->assertSame([self::ID_B], $notes);
    }

    public function testItemsSeparatesFoldersAndNotes(): void
    {
        [$folders, $notes] = Input::items([
            'items' => [
                ['type' => 'folder', 'id' => self::ID_A],
                ['type' => 'note', 'id' => self::ID_B],
            ],
        ]);

        $this->assertSame([self::ID_A], $folders);
        $this->assertSame([self::ID_B], $notes);
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidItemsProvider(): iterable
    {
        yield 'missing' => [[]];
        yield 'items not array' => [['items' => 'x']];
        yield 'items null' => [['items' => null]];
        yield 'empty list' => [['items' => []]];
        yield 'object not list' => [['items' => ['a' => ['type' => 'folder', 'id' => self::ID_A]]]];
        yield 'bad type' => [['items' => [['type' => 'file', 'id' => self::ID_A]]]];
        yield 'missing type' => [['items' => [['id' => self::ID_A]]]];
        yield 'bad id' => [['items' => [['type' => 'note', 'id' => 'nope']]]];
        yield 'missing id' => [['items' => [['type' => 'note']]]];
        yield 'non-array item' => [['items' => ['folder']]];
        yield 'over 1000 entries' => [['items' => array_fill(0, 1001, ['type' => 'note', 'id' => self::ID_A])]];
    }

    #[DataProvider('invalidItemsProvider')]
    public function testItemsRejectsInvalidInput(array $data): void
    {
        $this->expectException(ValidationFailed::class);
        Input::items($data);
    }

    public function testItemsAcceptsExactly1000Entries(): void
    {
        $items = [];
        for ($i = 0; $i < 1000; $i++) {
            $items[] = ['type' => 'note', 'id' => sprintf('00000000-0000-4000-8000-%012d', $i)];
        }

        [, $notes] = Input::items(['items' => $items]);

        $this->assertCount(1000, $notes);
    }
}
