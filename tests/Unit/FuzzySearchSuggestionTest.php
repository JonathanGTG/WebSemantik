<?php

namespace Tests\Unit;

use App\Http\Controllers\FilmController;
use ReflectionMethod;
use Tests\TestCase;

class FuzzySearchSuggestionTest extends TestCase
{
    protected function suggest(string $keyword): ?string
    {
        $controller = new FilmController;
        $ref = new ReflectionMethod($controller, 'findFuzzyKeywordSuggestion');
        $ref->setAccessible(true);

        return $ref->invoke($controller, $keyword);
    }

    public function test_common_typos_and_missing_spaces_are_corrected(): void
    {
        $this->assertSame('Aladdin', $this->suggest('aladin'));
        $this->assertSame('Spider-Man', $this->suggest('spideman'));
        $this->assertSame('Toy Story', $this->suggest('toystory'));
        $this->assertSame('Avenger', $this->suggest('avanger'));
        $this->assertSame('Avengers', $this->suggest('avangers'));
        $this->assertSame('Mulan', $this->suggest('mulna'));
        $this->assertSame('Iron Man', $this->suggest('ironman'));
        $this->assertSame('Coco', $this->suggest('coko'));
    }

    public function test_unrelated_gibberish_returns_null(): void
    {
        $this->assertNull($this->suggest('zzzzqqqq'));
        $this->assertNull($this->suggest('ab'));
    }
}
