<?php

namespace Tests\Unit;

use App\Http\Controllers\FilmController;
use ReflectionMethod;
use Tests\TestCase;

class SoundtrackMatchingTest extends TestCase
{
    protected function invokeProtected(string $method, array $args): mixed
    {
        $controller = new FilmController;
        $ref = new ReflectionMethod($controller, $method);
        $ref->setAccessible(true);

        return $ref->invokeArgs($controller, $args);
    }

    public function test_album_scoring_picks_official_matching_album_and_rejects_noise(): void
    {
        $candidates = [
            [
                'id' => 'frozen2',
                'name' => 'Frozen 2 (Original Motion Picture Soundtrack)',
                'artists' => [['name' => 'Disney']],
                'release_date' => '2019-11-15',
                'total_tracks' => 46,
            ],
            [
                'id' => 'frozen_piano',
                'name' => 'Frozen (Solo Piano Cover)',
                'artists' => [['name' => 'Piano Tribute']],
                'release_date' => '2014-01-01',
                'total_tracks' => 12,
            ],
            [
                'id' => 'frozen_jp',
                'name' => 'Frozen (Japanese Original Motion Picture Soundtrack)',
                'artists' => [['name' => 'Various Artists']],
                'release_date' => '2013-11-25',
                'total_tracks' => 32,
            ],
            [
                'id' => 'frozen_official',
                'name' => 'Frozen (Original Motion Picture Soundtrack)',
                'artists' => [['name' => 'Disney'], ['name' => 'Christophe Beck']],
                'release_date' => '2013-01-01',
                'total_tracks' => 32,
            ],
        ];

        $best = $this->invokeProtected('pickBestSoundtrackAlbum', [$candidates, 'Frozen', 2013]);

        $this->assertNotNull($best);
        $this->assertSame('frozen_official', $best['id']);
    }

    public function test_album_scoring_rejects_unrelated_movies_sharing_words(): void
    {
        $candidates = [
            [
                'id' => 'soul_men',
                'name' => 'Soul Men - Original Motion Picture Soundtrack',
                'artists' => [['name' => 'Various Artists']],
                'release_date' => '2008-01-01',
                'total_tracks' => 12,
            ],
            [
                'id' => 'cocomelon',
                'name' => 'CoComelon Kids Hits',
                'artists' => [['name' => 'CoComelon']],
                'release_date' => '2020-01-01',
                'total_tracks' => 20,
            ],
            [
                'id' => 'tangled_xmas',
                'name' => 'Tangled Up In Christmas (Original Motion Picture Soundtrack)',
                'artists' => [['name' => 'Various Artists']],
                'release_date' => '2025-12-16',
                'total_tracks' => 43,
            ],
        ];

        $this->assertNull($this->invokeProtected('pickBestSoundtrackAlbum', [$candidates, 'Soul', 2020]));
        $this->assertNull($this->invokeProtected('pickBestSoundtrackAlbum', [$candidates, 'Coco', 2017]));
        $this->assertNull($this->invokeProtected('pickBestSoundtrackAlbum', [$candidates, 'Tangled', 2010]));
    }

    public function test_album_scoring_distinguishes_remakes_by_release_year(): void
    {
        $candidates = [
            [
                'id' => 'aladdin_1992',
                'name' => 'Aladdin (Original Motion Picture Soundtrack)',
                'artists' => [['name' => 'Various Artists']],
                'release_date' => '1992-01-01',
                'total_tracks' => 21,
            ],
            [
                'id' => 'aladdin_2019',
                'name' => 'Aladdin (Original Motion Picture Soundtrack)',
                'artists' => [['name' => 'Various Artists']],
                'release_date' => '2019-05-22',
                'total_tracks' => 37,
            ],
        ];

        $best1992 = $this->invokeProtected('pickBestSoundtrackAlbum', [$candidates, 'Aladdin', 1992]);
        $best2019 = $this->invokeProtected('pickBestSoundtrackAlbum', [$candidates, 'Aladdin', 2019]);

        $this->assertSame('aladdin_1992', $best1992['id']);
        $this->assertSame('aladdin_2019', $best2019['id']);
    }

    public function test_track_extraction_eliminates_double_titles_reprises_and_parts(): void
    {
        $rawTracks = [
            ['id' => 't1', 'name' => 'Remember Me (Ernesto de la Cruz)', 'artists' => [['name' => 'Benjamin Bratt']]],
            ['id' => 't2', 'name' => 'Remember Me (Lullaby)', 'artists' => [['name' => 'Gael Garcia Bernal']]],
            ['id' => 't3', 'name' => 'Remember Me (Dúo)', 'artists' => [['name' => 'Miguel']]],
            ['id' => 't4', 'name' => 'Main Title: Prologue Pt. 1', 'artists' => [['name' => 'Alan Menken']]],
            ['id' => 't5', 'name' => 'Main Title: Prologue Pt. 2', 'artists' => [['name' => 'Alan Menken']]],
            ['id' => 't6', 'name' => 'A Whole New World', 'artists' => [['name' => 'Mena Massoud']]],
            ['id' => 't7', 'name' => 'A Whole New World (End Title)', 'artists' => [['name' => 'ZAYN']]],
            ['id' => 't8', 'name' => 'Un Poco Loco - Instrumental', 'artists' => [['name' => 'Michael Giacchino']]],
            ['id' => 't9', 'name' => 'Un Poco Loco', 'artists' => [['name' => 'Anthony Gonzalez']]],
            ['id' => 't10', 'name' => 'Proud Corazón (Karaoke)', 'artists' => [['name' => 'Disney']]],
            ['id' => 't11', 'name' => 'Proud Corazón', 'artists' => [['name' => 'Anthony Gonzalez']]],
            ['id' => 't12', 'name' => 'La Llorona', 'artists' => [['name' => 'Alanna Ubach']]],
        ];

        $result = $this->invokeProtected('extractUniqueAlbumTracks', [$rawTracks, 'https://img/art.jpg', 6]);

        $this->assertCount(6, $result);
        $ids = array_column($result, 'trackId');
        $this->assertSame(['t1', 't4', 't6', 't9', 't11', 't12'], $ids);
    }
}
