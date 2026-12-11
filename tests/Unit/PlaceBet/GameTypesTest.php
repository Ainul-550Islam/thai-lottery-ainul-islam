<?php

declare(strict_types=1);

namespace Tests\Unit\PlaceBet;

use App\Support\PlaceBet\GameTypes;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class GameTypesTest extends TestCase
{
    /** @var list<array{label: string, digits: int}> */
    private const DISPLAY = [
        ['label' => '2D', 'digits' => 2],
        ['label' => '3D', 'digits' => 3],
        ['label' => '3D Special', 'digits' => 3],
        ['label' => '4D', 'digits' => 4],
    ];

    public function test_display_markets_become_game_types_with_slugs_from_their_labels(): void
    {
        $types = GameTypes::list([], self::DISPLAY);

        $this->assertSame(['2d', '3d', '3d-special', '4d'], array_column($types, 'slug'));
        $this->assertSame(['2D', '3D', '3D Special', '4D'], array_column($types, 'label'));
        $this->assertSame([2, 3, 3, 4], array_column($types, 'digits'));
        $this->assertSame([null, null, null, null], array_column($types, 'market'));
    }

    public function test_real_markets_replace_the_display_markets_and_slug_from_their_key(): void
    {
        $types = GameTypes::list([
            'two_digit' => ['label' => '2D', 'digits' => 2, 'multiplier' => 90],
            'three_digit' => ['label' => 'สามตัว', 'digits' => 3, 'multiplier' => 800],
        ], self::DISPLAY);

        // The key is the same in every language, so the URL does not change with the visitor's language.
        $this->assertSame(['two-digit', 'three-digit'], array_column($types, 'slug'));
        $this->assertSame(['two_digit', 'three_digit'], array_column($types, 'market'));
        $this->assertSame(['2D', 'สามตัว'], array_column($types, 'label'));
    }

    public function test_slugs_stay_unique(): void
    {
        $types = GameTypes::list([
            'a_b' => ['label' => 'One', 'digits' => 2],
            'a-b' => ['label' => 'Two', 'digits' => 3],
            'a b' => ['label' => 'Three', 'digits' => 4],
        ], []);

        $this->assertSame(['a-b', 'a-b-2', 'a-b-3'], array_column($types, 'slug'));
    }

    public function test_find_returns_the_first_type_without_a_slug_and_null_for_an_unknown_one(): void
    {
        $types = GameTypes::list([], self::DISPLAY);

        $this->assertSame('2d', GameTypes::find($types, null)['slug']);
        $this->assertSame('2d', GameTypes::find($types, '')['slug']);
        $this->assertSame('3d-special', GameTypes::find($types, '3d-special')['slug']);
        $this->assertSame('3d-special', GameTypes::find($types, '3D-Special')['slug']);
        $this->assertNull(GameTypes::find($types, '5d'));
    }

    public function test_for_digits_returns_the_first_type_with_that_many_digits(): void
    {
        $types = GameTypes::list([], self::DISPLAY);

        $this->assertSame('2d', GameTypes::forDigits($types, 2)['slug']);
        $this->assertSame('3d', GameTypes::forDigits($types, 3)['slug']);
        $this->assertSame('4d', GameTypes::forDigits($types, 4)['slug']);
        $this->assertNull(GameTypes::forDigits($types, 6));
    }

    public function test_a_game_without_any_market_is_a_loud_error(): void
    {
        $this->expectException(UnexpectedValueException::class);

        GameTypes::list([], []);
    }

    public function test_a_market_without_a_label_or_digits_is_a_loud_error(): void
    {
        $this->expectException(UnexpectedValueException::class);

        GameTypes::list(['two_digit' => ['multiplier' => 90]], self::DISPLAY);
    }

    public function test_a_display_market_without_a_label_or_digits_is_a_loud_error(): void
    {
        $this->expectException(UnexpectedValueException::class);

        GameTypes::list([], [['label' => '2D']]);
    }
}
