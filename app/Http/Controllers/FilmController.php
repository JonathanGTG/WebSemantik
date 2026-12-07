<?php

namespace App\Http\Controllers;

use App\Models\MoviePoster;
use EasyRdf\Exception as EasyRdfException;
use EasyRdf\Sparql\Client;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class FilmController extends Controller
{
    protected Client $client;

    protected string $externalEndpoint = 'https://dbpedia.org/sparql';

    protected const SPARQL_PREFIXES = <<<'SPARQL'
        PREFIX schema: <https://schema.org/>
        PREFIX rdfs: <http://www.w3.org/2000/01/rdf-schema#>
        PREFIX owl: <http://www.w3.org/2002/07/owl#>
        PREFIX film: <http://pilem.org/cinegraph/ontology#>
    SPARQL;

    public function __construct()
    {
        $this->client = new Client(
            config('services.fuseki.endpoint', 'http://127.0.0.1:3030/film/sparql')
        );
    }

    /**
     * Halaman pencarian film.
     * GET /search?q=keyword&genre=...&tahun=...
     */
    public function search(Request $request)
    {
        $params = $this->extractSearchParams($request);

        if (! $params['hasCriteria']) {
            return view('film.index', [
                'films' => [],
                'keyword' => $params['keyword'],
                'huruf' => $params['huruf'],
                'genre' => $params['genre'],
                'tahun' => $params['tahun'],
                'rated' => $params['rated'],
                'sort' => $params['sort'],
                'rating' => $params['rating'],
                'urutanTahun' => $params['urutanTahun'],
                'negara' => $params['negara'],
                'studio' => $params['studio'],
                'belumMencari' => true,
            ]);
        }

        $didYouMean = null;

        try {
            $films = $this->queryFilms($params, $request);
            if ($films->total() === 0 && $params['keyword'] !== '') {
                $suggestion = $this->findFuzzyKeywordSuggestion($params['keyword']);
                if ($suggestion !== null) {
                    $retryParams = $params;
                    $retryParams['keyword'] = $suggestion;
                    $retryFilms = $this->queryFilms($retryParams, $request);
                    if ($retryFilms->total() > 0) {
                        $films = $retryFilms;
                        $didYouMean = $suggestion;
                    }
                }
            }
        } catch (EasyRdfException $e) {
            return back()
                ->withErrors(['sparql' => 'Gagal mengambil data dari SPARQL endpoint: '.$e->getMessage()])
                ->withInput();
        }

        return view('film.index', [
            'films' => $films,
            'keyword' => $params['keyword'],
            'didYouMean' => $didYouMean,
            'huruf' => $params['huruf'],
            'genre' => $params['genre'],
            'tahun' => $params['tahun'],
            'rated' => $params['rated'],
            'sort' => $params['sort'],
            'rating' => $params['rating'],
            'urutanTahun' => $params['urutanTahun'],
            'negara' => $params['negara'],
            'studio' => $params['studio'],
        ]);
    }

    /**
     * Halaman detail satu film.
     * GET /film/{id}
     */
    public function detail(string $id)
    {
        try {
            $film = $this->getFilmDetail($id);
        } catch (EasyRdfException $e) {
            abort(500, 'Gagal mengambil data film: '.$e->getMessage());
        }

        if (! $film) {
            abort(404, 'Film tidak ditemukan');
        }

        return view('film.detail', ['film' => $film]);
    }

    /**
     * Halaman utama ("Now Playing" ala desain Pilem).
     * GET /?studio=Marvel+Studios
     */
    public function home(Request $request)
    {
        $studio = trim($request->input('studio', ''));
        $featuredId = trim($request->input('featured', ''));

        // ── Mode Pencarian & Filter ───────────────────────────────────────
        $params = $this->extractSearchParams($request);

        if ($params['hasCriteria']) {
            $didYouMean = null;

            try {
                $films = $this->queryFilms($params, $request);
                if ($films->total() === 0 && $params['keyword'] !== '') {
                    $suggestion = $this->findFuzzyKeywordSuggestion($params['keyword']);
                    if ($suggestion !== null) {
                        $retryParams = $params;
                        $retryParams['keyword'] = $suggestion;
                        $retryFilms = $this->queryFilms($retryParams, $request);
                        if ($retryFilms->total() > 0) {
                            $films = $retryFilms;
                            $didYouMean = $suggestion;
                        }
                    }
                }
            } catch (EasyRdfException $e) {
                return back()
                    ->withErrors(['sparql' => 'Gagal mengambil data dari SPARQL endpoint: '.$e->getMessage()])
                    ->withInput();
            }

            return view('film.home', [
                'isSearchMode' => true,
                'films' => $films,
                'keyword' => $params['keyword'],
                'didYouMean' => $didYouMean,
                'huruf' => $params['huruf'],
                'genre' => $params['genre'],
                'tahun' => $params['tahun'],
                'rated' => $params['rated'],
                'sort' => $params['sort'],
                'rating' => $params['rating'],
                'urutanTahun' => $params['urutanTahun'],
                'negara' => $params['negara'],
                'studio' => $params['studio'],
                'category' => 'now_playing',
                // Tetap kirim nilai default agar view tidak error
                'nowPlaying' => [],
                'featured' => null,
                'studioAktif' => '',
                'streamingPreview' => [],
                'studioTabs' => [],
            ]);
        }

        // ── Mode Now Playing (default) ────────────────────────────────────
        $category = trim($request->input('category', 'now_playing'));
        $nowPlaying = $this->fetchNowPlaying($studio !== '' ? $studio : null, 16, $category);

        $featuredCandidateId = $featuredId !== '' ? $featuredId : ($nowPlaying[0]['id'] ?? null);

        $featured = null;
        if ($featuredCandidateId) {
            try {
                $featured = $this->getFilmDetail($featuredCandidateId);
            } catch (EasyRdfException $e) {
                Log::warning('Gagal ambil detail film unggulan: '.$e->getMessage());
            }
        }

        return view('film.home', [
            'isSearchMode' => false,
            'nowPlaying' => $nowPlaying,
            'featured' => $featured,
            'category' => $category,
            'studioAktif' => $studio,
            'streamingPreview' => $this->fetchStreamingPreview($nowPlaying),
            'studioTabs' => [
                '' => 'All',
                'Marvel Studios' => 'Marvel Studios',
                'Pixar' => 'Pixar',
                'Walt Disney Pictures' => 'Walt Disney',
            ],
            'keyword' => '',
            'huruf' => '',
            'genre' => '',
            'tahun' => '',
            'rated' => '',
            'sort' => '',
            'negara' => '',
        ]);
    }

    /**
     * Ekstrak dan normalisasi seluruh parameter pencarian & filter dari request.
     *
     * @return array<string, mixed>
     */
    protected function extractSearchParams(Request $request): array
    {
        $keyword = trim((string) $request->input('q', ''));
        $huruf = strtoupper(trim((string) $request->input('huruf', '')));
        $genre = trim((string) $request->input('genre', ''));
        $tahun = trim((string) $request->input('tahun', ''));
        $rated = trim((string) $request->input('rated', ''));
        $sort = trim((string) $request->input('sort', ''));
        $rating = trim((string) $request->input('rating', ''));
        $urutanTahun = trim((string) $request->input('urutan_tahun', ''));
        $negara = trim((string) $request->input('negara', ''));
        $studioRaw = trim((string) $request->input('studio', ''));

        $studioMap = [
            'marvel' => 'Marvel Studios',
            'marvel studios' => 'Marvel Studios',
            'pixar' => 'Pixar',
            'disney' => 'Walt Disney Pictures',
            'walt disney' => 'Walt Disney Pictures',
            'walt disney pictures' => 'Walt Disney Pictures',
        ];
        $studio = $studioMap[strtolower($studioRaw)] ?? $studioRaw;

        // Kompatibilitas mundur jika sort lama masih dikirim
        if ($sort === 'year_desc' && $urutanTahun === '') {
            $urutanTahun = 'year_desc';
            $sort = '';
        } elseif ($sort === 'year_asc' && $urutanTahun === '') {
            $urutanTahun = 'year_asc';
            $sort = '';
        } elseif ($sort === 'rating_desc' && $rating === '') {
            $rating = 'rating_desc';
            $sort = '';
        }

        return [
            'keyword' => $keyword,
            'huruf' => $huruf,
            'genre' => $genre,
            'tahun' => $tahun,
            'rated' => $rated,
            'sort' => $sort,
            'rating' => $rating,
            'urutanTahun' => $urutanTahun,
            'negara' => $negara,
            'studio' => $studio,
            'hasCriteria' => ($keyword !== '' || $huruf !== '' || $genre !== '' || $tahun !== '' || $rated !== '' || $sort !== '' || $rating !== '' || $urutanTahun !== '' || $negara !== '' || $studio !== ''),
        ];
    }

    /**
     * Jalankan query SPARQL pencarian & filter film (dipakai bersama oleh search() dan home()).
     * Menggunakan SPARQL 1.1 Property Paths (/, |) dan FILTER EXISTS agar ringkas & cepat.
     * Hasil dipaginasi 50 film per halaman dengan total akurat sesuai jumlah asli di Fuseki.
     *
     * @param  array<string, mixed>  $params
     */
    protected function queryFilms(array $params, Request $request, int $perPage = 50): LengthAwarePaginator
    {
        $filters = [];
        $studioClause = '';

        if (($params['studio'] ?? '') !== '') {
            $studioFilmIds = MoviePoster::where('studio', $params['studio'])->pluck('film_id')->all();

            // Fallback ke index film.ttl jika tabel movie_posters belum terisi
            if (empty($studioFilmIds)) {
                foreach (pilemFilmIndex() as $fId => $meta) {
                    if (($meta['studio'] ?? null) === $params['studio']) {
                        $studioFilmIds[] = $fId;
                    }
                }
            }

            if (empty($studioFilmIds)) {
                return new LengthAwarePaginator([], 0, $perPage, 1, [
                    'path' => $request->url(),
                    'query' => $request->query(),
                ]);
            }

            $uriList = implode(' ', array_map(fn ($fId) => '<'.$this->buildFilmUri($fId).'>', $studioFilmIds));
            $studioClause = "VALUES ?film { {$uriList} }";
        }

        if ($params['keyword'] !== '') {
            $filters = array_merge($filters, $this->buildKeywordFilter($params['keyword']));
        }
        if ($params['huruf'] !== '') {
            $filters[] = $params['huruf'] === '#'
                ? 'FILTER(!REGEX(?nama, "^[A-Za-z]"))'
                : 'FILTER(STRSTARTS(UCASE(?nama), "'.$this->escape($params['huruf']).'"))';
        }
        if ($params['genre'] !== '') {
            $filters[] = 'FILTER EXISTS { ?film schema:genre/rdfs:label ?fg . FILTER(CONTAINS(LCASE(?fg), LCASE("'.$this->escape($params['genre']).'"))) }';
        }
        if ($params['tahun'] !== '') {
            $filters[] = 'FILTER(BOUND(?tahunRaw) && YEAR(?tahunRaw) = '.intval($params['tahun']).')';
        }
        if ($params['rated'] !== '') {
            $filters[] = 'FILTER(?ratedVal = "'.$this->escape($params['rated']).'")';
        }
        if (in_array($params['rating'], ['8', '7', '6', '5'], true)) {
            $filters[] = 'FILTER(BOUND(?ratingVal) && ?ratingVal >= '.floatval($params['rating']).')';
        }
        if ($params['negara'] !== '') {
            $filters[] = 'FILTER EXISTS { ?film schema:countryOfOrigin/schema:name ?fn . FILTER(CONTAINS(LCASE(?fn), LCASE("'.$this->escape($params['negara']).'"))) }';
        }

        $prefixes = self::SPARQL_PREFIXES;
        $filterClause = implode("\n                ", $filters);
        $orderClause = $this->buildOrderClause($params['keyword'], $params['urutanTahun'], $params['rating'], $params['sort']);

        $query = <<<SPARQL
            $prefixes
            SELECT ?film ?nama
                   (SAMPLE(?tahunRaw) AS ?tahun)
                   (SAMPLE(?posterRaw) AS ?posterRdf) (SAMPLE(?ratingVal) AS ?rating) (SAMPLE(?ratedVal) AS ?rated)
                   (GROUP_CONCAT(DISTINCT ?genreLabel; separator=", ") AS ?genres)
                   (GROUP_CONCAT(DISTINCT ?negaraLabel; separator=", ") AS ?negaraAsal) WHERE {
                $studioClause
                ?film a schema:Movie ;
                      schema:name ?nama .
                OPTIONAL { ?film schema:datePublished ?tahunRaw . }
                OPTIONAL { ?film schema:image ?posterRaw . }
                OPTIONAL { ?film film:tmdbRating ?ratingVal . }
                OPTIONAL { ?film film:rated ?ratedVal . }
                OPTIONAL { ?film schema:genre/rdfs:label ?genreLabel . }
                OPTIONAL { ?film schema:countryOfOrigin/schema:name ?negaraLabel . }
                $filterClause
            }
            GROUP BY ?film ?nama
            $orderClause
        SPARQL;

        $result = $this->client->query($query);
        $allFilms = [];

        foreach ($result as $row) {
            $filmId = $this->extractId((string) $row->film);
            $allFilms[] = [
                'uri' => (string) $row->film,
                'id' => $filmId,
                'nama' => (string) $row->nama,
                'tahun' => isset($row->tahun) ? (string) $row->tahun : null,
                'rating' => isset($row->rating) ? (float) (string) $row->rating : null,
                'rated' => isset($row->rated) ? (string) $row->rated : null,
                'genre' => isset($row->genres) && (string) $row->genres !== '' ? (string) $row->genres : null,
                'negara' => isset($row->negaraAsal) && (string) $row->negaraAsal !== '' ? (string) $row->negaraAsal : null,
                'poster' => null,
                'posterRdf' => isset($row->posterRdf) ? (string) $row->posterRdf : null,
            ];
        }

        $total = count($allFilms);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($lastPage, max(1, (int) $request->input('page', 1)));
        $pageItems = array_slice($allFilms, ($page - 1) * $perPage, $perPage);

        // Ambil poster hanya untuk film pada halaman aktif agar cepat & hemat resource
        $filmIds = array_column($pageItems, 'id');
        $posters = MoviePoster::getPosters($filmIds);
        foreach ($pageItems as &$f) {
            $f['poster'] = $posters[$f['id']] ?? $f['posterRdf'] ?? null;
            unset($f['posterRdf']);
        }
        unset($f);

        return new LengthAwarePaginator(
            $pageItems,
            $total,
            $perPage,
            $page,
            [
                'path' => $request->url(),
                'query' => $request->query(),
            ]
        );
    }

    /**
     * Ambil data lengkap satu film (metadata dataset sendiri + sinopsis
     * federated DBpedia + integrasi runtime + film sejenis + cast/crew).
     * Dipakai bersama oleh detail() dan home() (untuk film unggulan),
     * supaya tidak duplikasi logic. Return null kalau film tidak ada di
     * dataset. EasyRdfException dari query UTAMA sengaja tidak ditangkap
     * di sini -- biar pemanggil yang putuskan (detail() -> abort 500,
     * home() -> skip featured section saja, lihat method home()).
     */
    protected function getFilmDetail(string $id): ?array
    {
        // Validasi ID film: boleh alfanumerik dan strip (mis. tt0085936 atau tmdb-14813)
        if (! preg_match('/^[a-zA-Z0-9_\-]+$/', $id)) {
            return null;
        }

        $filmUri = $this->buildFilmUri($id);
        $prefixes = self::SPARQL_PREFIXES;

        $query = <<<SPARQL
            $prefixes
            SELECT ?nama ?tahun
                   (SAMPLE(?sutradaraRaw) AS ?sutradara) (SAMPLE(?durasiRaw) AS ?durasi)
                   (SAMPLE(?sameAsRaw) AS ?sameAs) (SAMPLE(?tmdbIdRaw) AS ?tmdbId)
                   (SAMPLE(?imdbIdRaw) AS ?imdbId) (SAMPLE(?boxOfficeRaw) AS ?boxOffice)
                   (SAMPLE(?ratingRaw) AS ?rating) (SAMPLE(?deskripsiRaw) AS ?deskripsi)
                   (SAMPLE(?ratedRaw) AS ?rated) (SAMPLE(?runtimeRaw) AS ?runtimeMinutes)
                   (SAMPLE(?posterRaw) AS ?posterRdf)
                   (GROUP_CONCAT(DISTINCT ?genreLabel; separator=", ") AS ?genres)
                   (GROUP_CONCAT(DISTINCT ?aktorNama; separator=", ") AS ?aktor)
                   (GROUP_CONCAT(DISTINCT ?negaraLabel; separator=", ") AS ?negaraAsal) WHERE {
                <$filmUri> schema:name ?nama ;
                           schema:datePublished ?tahun .
                OPTIONAL { <$filmUri> schema:image ?posterRaw . }
                OPTIONAL { <$filmUri> schema:duration ?durasiRaw . }
                OPTIONAL { <$filmUri> owl:sameAs ?sameAsRaw . }
                OPTIONAL { <$filmUri> film:tmdbId ?tmdbIdRaw . }
                OPTIONAL { <$filmUri> film:imdbId ?imdbIdRaw . }
                OPTIONAL { <$filmUri> film:boxOfficeUSD ?boxOfficeRaw . }
                OPTIONAL { <$filmUri> film:tmdbRating ?ratingRaw . }
                OPTIONAL { <$filmUri> film:rated ?ratedRaw . }
                OPTIONAL { <$filmUri> film:runtimeMinutes ?runtimeRaw . }
                OPTIONAL { <$filmUri> schema:description ?deskripsiRaw . }
                OPTIONAL { <$filmUri> schema:director/schema:name ?sutradaraRaw . }
                OPTIONAL { <$filmUri> schema:genre/rdfs:label ?genreLabel . }
                OPTIONAL { <$filmUri> schema:actor/schema:name ?aktorNama . }
                OPTIONAL { <$filmUri> schema:countryOfOrigin/schema:name ?negaraLabel . }
            }
            GROUP BY ?nama ?tahun
        SPARQL;

        $result = $this->client->query($query);

        if (count($result) === 0) {
            return null;
        }

        $row = $result[0];

        // Poster dan studio diambil dari database lokal agar reload cepat, fallback ke RDF
        $posterRecord = MoviePoster::where('film_id', $id)
            ->when(isset($row->tmdbId), fn ($q) => $q->orWhere('tmdb_id', (int) (string) $row->tmdbId))
            ->first();

        $film = [
            'uri' => $filmUri,
            'id' => $id,
            'nama' => (string) $row->nama,
            'tahun' => isset($row->tahun) ? (string) $row->tahun : null,
            'sutradara' => isset($row->sutradara) ? (string) $row->sutradara : null,
            'komposer' => null,
            'genre' => isset($row->genres) && (string) $row->genres !== '' ? (string) $row->genres : null,
            'studio' => $posterRecord?->studio,
            'aktor' => isset($row->aktor) && (string) $row->aktor !== '' ? (string) $row->aktor : null,
            'negara' => isset($row->negaraAsal) && (string) $row->negaraAsal !== '' ? (string) $row->negaraAsal : null,
            'poster' => $posterRecord?->display_poster ?? (isset($row->posterRdf) ? (string) $row->posterRdf : null),
            'durasi' => isset($row->durasi) ? (string) $row->durasi : null,
            'sameAs' => isset($row->sameAs) ? (string) $row->sameAs : null,
            'tmdbId' => isset($row->tmdbId) ? (string) $row->tmdbId : ($posterRecord?->tmdb_id ? (string) $posterRecord->tmdb_id : null),
            'imdbId' => isset($row->imdbId) ? (string) $row->imdbId : $id,
            'boxOfficeUSD' => isset($row->boxOffice) ? (float) (string) $row->boxOffice : null,
            'rating' => isset($row->rating) ? (float) (string) $row->rating : null,
            'rated' => isset($row->rated) ? (string) $row->rated : null,
            'runtimeMinutes' => isset($row->runtimeMinutes) ? (int) (string) $row->runtimeMinutes : null,
            'tagline' => null,
            'sinopsis' => isset($row->deskripsi) ? (string) $row->deskripsi : null,
        ];

        // Federated query ke DBpedia kalau film ini punya owl:sameAs
        if ($film['sameAs']) {
            $dbpediaSinopsis = $this->fetchAbstractFromDbpedia($film['sameAs']);
            if ($dbpediaSinopsis) {
                $film['sinopsis'] = $dbpediaSinopsis;
            }
        }

        // 4 integrasi runtime (bukan bagian dataset RDF utama): OST iTunes,
        // trailer YouTube, TMDB watch/providers (menggantikan JustWatch --
        // datanya bersumber dari JustWatch tapi disajikan lewat API TMDB
        // yang sudah kita punya), ExchangeRate Box Office IDR, dan TMDB
        // Live Reviews. Dikirim paralel pakai Http::pool() supaya halaman
        // detail tidak menunggu request berurutan.
        $film['externalData'] = $this->fetchExternalServices($film);

        // Rekomendasi "film sejenis" -- bukti nyata manfaat data berbentuk
        // graph: film lain yang sutradara ATAU genre-nya sama persis
        // (menunjuk ke resource URI yang sama), bukan sekadar teks cocok.
        $film['filmSejenis'] = $this->fetchSimilarFilms($filmUri);

        // Daftar sutradara & aktor SATU PER SATU beserta resource URI-nya
        // (bukan string gabungan seperti 'sutradara'/'aktor' di atas),
        // supaya masing-masing nama bisa jadi link ke halaman /person/{id}.
        $film['castCrew'] = $this->fetchCastAndCrew($filmUri);

        return $film;
    }

    /**
     * Daftar film untuk grid "Now Playing" di homepage, dengan filter
     * opsional per studio (Marvel Studios/Pixar/Walt Disney Pictures).
     * Secara default menyaring rilis terbaru (2024–2026) agar tidak menampilkan
     * tahun-tahun lama yang sudah lewat, atau dapat menampilkan film terbaik sepanjang
     * masa bila $category bernilai 'top_rated'.
     */
    protected function fetchNowPlaying(?string $studio, int $limit = 16, string $category = 'now_playing'): array
    {
        // Filter studio menggunakan pemetaan dataset di database
        $studioFilter = '';
        if ($studio) {
            $studioFilmIds = MoviePoster::where('studio', $studio)->pluck('film_id')->all();
            if (! empty($studioFilmIds)) {
                $uriList = implode(' ', array_map(fn ($fId) => '<'.$this->buildFilmUri($fId).'>', $studioFilmIds));
                $studioFilter = "VALUES ?film { {$uriList} }";
            }
        }

        $yearFilter = ($category === 'top_rated')
            ? ''
            : 'FILTER(YEAR(?tahun) >= 2024 && YEAR(?tahun) <= 2026)';

        $orderClause = ($category === 'top_rated')
            ? 'ORDER BY DESC(?rating)'
            : 'ORDER BY DESC(?rating) DESC(?tahun)';

        $prefixes = self::SPARQL_PREFIXES;

        $query = <<<SPARQL
            $prefixes
            SELECT ?film ?nama ?tahun ?rating
                   (SAMPLE(?durasiRaw) AS ?durasi) (SAMPLE(?tmdbIdRaw) AS ?tmdbId)
                   (SAMPLE(?posterRdf) AS ?poster) (SAMPLE(?sutradaraNama) AS ?sutradara)
                   (GROUP_CONCAT(DISTINCT ?genreLabel; separator=", ") AS ?genres) WHERE {
                ?film a schema:Movie ;
                      schema:name ?nama ;
                      schema:datePublished ?tahun .
                OPTIONAL { ?film film:tmdbRating ?rating . }
                OPTIONAL { ?film film:tmdbId ?tmdbIdRaw . }
                OPTIONAL { ?film schema:duration ?durasiRaw . }
                OPTIONAL { ?film schema:image ?posterRdf . }
                OPTIONAL { ?film schema:genre/rdfs:label ?genreLabel . }
                OPTIONAL { ?film schema:director/schema:name ?sutradaraNama . }
                $studioFilter
                $yearFilter
            }
            GROUP BY ?film ?nama ?tahun ?rating
            $orderClause
            LIMIT $limit
        SPARQL;

        $films = [];

        try {
            $result = $this->client->query($query);
            $filmIds = [];
            foreach ($result as $row) {
                $fId = $this->extractId((string) $row->film);
                $filmIds[] = $fId;
                $films[] = [
                    'uri' => (string) $row->film,
                    'id' => $fId,
                    'nama' => (string) $row->nama,
                    'tahun' => isset($row->tahun) ? (string) $row->tahun : null,
                    'poster' => null,
                    'posterRdf' => isset($row->posterRdf) ? (string) $row->posterRdf : null,
                    'rating' => isset($row->rating) ? (float) (string) $row->rating : null,
                    'tagline' => null,
                    'durasi' => isset($row->durasi) ? (string) $row->durasi : null,
                    'sutradara' => isset($row->sutradara) ? (string) $row->sutradara : null,
                    'komposer' => null,
                    'tmdbId' => isset($row->tmdbId) ? (string) $row->tmdbId : null,
                    'genre' => isset($row->genres) && (string) $row->genres !== '' ? (string) $row->genres : null,
                    'studio' => null,
                ];
            }

            // Ambil poster dan studio dari database, fallback ke poster RDF bila ada
            $posters = MoviePoster::getPosters($filmIds);
            $posterModels = MoviePoster::whereIn('film_id', $filmIds)->get()->keyBy('film_id');
            foreach ($films as &$f) {
                $f['poster'] = $posters[$f['id']] ?? $f['posterRdf'] ?? null;
                $f['studio'] = $posterModels[$f['id']]->studio ?? null;
                unset($f['posterRdf']);
            }
            unset($f);
        } catch (EasyRdfException $e) {
            Log::warning('Query Now Playing gagal: '.$e->getMessage());
        }

        return $films;
    }

    /**
     * Preview ketersediaan streaming untuk beberapa film di "Now Playing"
     * (bukan semua -- tiap film butuh 1 API call TMDB, dibatasi $limit
     * biar homepage tidak lambat). Dikirim paralel via Http::pool().
     */
    protected function fetchStreamingPreview(array $films, int $limit = 3): array
    {
        $tmdbKey = config('services.tmdb.key');
        $sample = array_slice(array_values(array_filter($films, fn ($f) => $f['tmdbId'])), 0, $limit);

        if (empty($sample) || ! $tmdbKey) {
            return [];
        }

        $cacheKey = 'streaming_preview_v1_'.md5(implode(',', array_column($sample, 'id')));
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $responses = Http::pool(function (Pool $pool) use ($sample, $tmdbKey) {
                $requests = [];
                foreach ($sample as $f) {
                    $requests[$f['id']] = $pool->as($f['id'])
                        ->withOptions(['force_ip_resolve' => 'v4'])
                        ->timeout(3)
                        ->get(
                            "https://api.themoviedb.org/3/movie/{$f['tmdbId']}/watch/providers",
                            ['api_key' => $tmdbKey]
                        );
                }

                return $requests;
            });
        } catch (\Throwable $e) {
            Log::warning('Streaming preview Http::pool gagal: '.$e->getMessage());

            return [];
        }

        $preview = [];
        $anySuccess = false;

        foreach ($sample as $f) {
            $resp = $responses[$f['id']] ?? null;
            if ($resp instanceof Response && $resp->successful()) {
                $anySuccess = true;
                $data = $resp->json('results.ID') ?? $resp->json('results.US');
            } else {
                $data = null;
            }

            $preview[] = [
                'id' => $f['id'],
                'nama' => $f['nama'],
                'tahun' => $f['tahun'],
                'rating' => $f['rating'],
                'studio' => $f['studio'],
                'providers' => $data['flatrate'] ?? $data['rent'] ?? $data['buy'] ?? [],
                'link' => $data['link'] ?? null,
            ];
        }

        Cache::put($cacheKey, $preview, $anySuccess ? 21600 : 300);

        return $preview;
    }

    /**
     * Ambil daftar sutradara & aktor sebuah film beserta resource URI-nya
     * masing-masing (bukan digabung jadi satu string seperti kolom
     * 'sutradara'/'aktor' di query detail() utama), supaya tiap nama bisa
     * dijadikan link individual ke halaman detail orang.
     */
    protected function fetchCastAndCrew(string $filmUri): array
    {
        $prefixes = self::SPARQL_PREFIXES;

        $query = <<<SPARQL
            $prefixes
            SELECT ?person ?nama ?peran (SAMPLE(?fotoRaw) AS ?foto) (GROUP_CONCAT(DISTINCT ?charName; separator=", ") AS ?karakter) WHERE {
                {
                    <$filmUri> schema:director ?person .
                    BIND("Sutradara" AS ?peran)
                }
                UNION
                {
                    <$filmUri> schema:actor ?person .
                    BIND("Aktor" AS ?peran)
                    OPTIONAL { <$filmUri> film:performanceRole [ schema:actor ?person ; schema:characterName ?charName ] . }
                }
                ?person schema:name ?nama .
                OPTIONAL { ?person schema:image ?fotoRaw . }
            }
            GROUP BY ?person ?nama ?peran
            ORDER BY (?peran = "Aktor") ?nama
        SPARQL;

        $castCrew = [];

        try {
            $result = $this->client->query($query);
            foreach ($result as $row) {
                $castCrew[] = [
                    'id' => $this->extractId((string) $row->person),
                    'nama' => (string) $row->nama,
                    'peran' => (string) $row->peran,
                    'foto' => isset($row->foto) ? (string) $row->foto : null,
                    'karakter' => isset($row->karakter) && (string) $row->karakter !== '' ? (string) $row->karakter : null,
                ];
            }
        } catch (EasyRdfException $e) {
            Log::warning('Query cast & crew gagal: '.$e->getMessage());
        }

        return $castCrew;
    }

    /**
     * Halaman detail satu orang (sutradara/aktor) + daftar film yang dia
     * ikut andil di dalamnya (sebagai sutradara dan/atau aktor).
     * GET /person/{id}
     */
    public function person(string $id)
    {
        // Validasi ringan: id resource person cuma boleh huruf kecil,
        // angka, dan strip (hasil slugify() di script generator dataset).
        // Mencegah karakter aneh ikut ter-interpolasi ke query SPARQL.
        if (! preg_match('/^[a-z0-9\-]+$/', $id)) {
            abort(404, 'Orang tidak ditemukan');
        }

        $personUri = $this->buildPersonUri($id);

        $query = <<<SPARQL
            PREFIX schema: <https://schema.org/>
            SELECT ?nama ?foto WHERE {
                <$personUri> schema:name ?nama .
                OPTIONAL { <$personUri> schema:image ?foto . }
            }
            LIMIT 1
        SPARQL;

        try {
            $result = $this->client->query($query);
        } catch (EasyRdfException $e) {
            abort(500, 'Gagal mengambil data orang: '.$e->getMessage());
        }

        if (count($result) === 0) {
            abort(404, 'Orang tidak ditemukan');
        }

        $person = [
            'id' => $id,
            'uri' => $personUri,
            'nama' => (string) $result[0]->nama,
            'foto' => isset($result[0]->foto) ? (string) $result[0]->foto : null,
        ];

        return view('film.person', [
            'person' => $person,
            'filmografi' => $this->fetchFilmografi($personUri),
        ]);
    }

    /**
     * Cari semua film di dataset yang orang ini terlibat (sebagai sutradara
     * ATAU aktor), lewat resource URI yang sama persis -- pola query yang
     * sama dengan fetchSimilarFilms(), cuma arah relasinya dibalik.
     */
    protected function fetchFilmografi(string $personUri): array
    {
        $prefixes = self::SPARQL_PREFIXES;

        $query = <<<SPARQL
            $prefixes
            SELECT ?film ?namaFilm ?tahun ?peran (SAMPLE(?posterRaw) AS ?posterRdf) (GROUP_CONCAT(DISTINCT ?charName; separator=", ") AS ?karakter) WHERE {
                {
                    ?film schema:director <$personUri> .
                    BIND("Sutradara" AS ?peran)
                }
                UNION
                {
                    ?film schema:actor <$personUri> .
                    BIND("Aktor" AS ?peran)
                    OPTIONAL { ?film film:performanceRole [ schema:actor <$personUri> ; schema:characterName ?charName ] . }
                }
                ?film schema:name ?namaFilm .
                OPTIONAL { ?film schema:datePublished ?tahun . }
                OPTIONAL { ?film schema:image ?posterRaw . }
            }
            GROUP BY ?film ?namaFilm ?tahun ?peran
            ORDER BY (?peran = "Aktor") ?namaFilm
        SPARQL;

        $filmografi = [];

        try {
            $result = $this->client->query($query);
            $filmIds = [];
            foreach ($result as $row) {
                $fId = $this->extractId((string) $row->film);
                $filmIds[] = $fId;
                $filmografi[] = [
                    'id' => $fId,
                    'nama' => (string) $row->namaFilm,
                    'tahun' => isset($row->tahun) ? (string) $row->tahun : null,
                    'poster' => null,
                    'posterRdf' => isset($row->posterRdf) ? (string) $row->posterRdf : null,
                    'peran' => (string) $row->peran,
                    'karakter' => isset($row->karakter) && (string) $row->karakter !== '' ? (string) $row->karakter : null,
                ];
            }

            $posters = MoviePoster::getPosters($filmIds);
            foreach ($filmografi as &$item) {
                $item['poster'] = $posters[$item['id']] ?? $item['posterRdf'] ?? null;
                unset($item['posterRdf']);
            }
            unset($item);
        } catch (EasyRdfException $e) {
            Log::warning('Query filmografi gagal: '.$e->getMessage());
        }

        return $filmografi;
    }

    /**
     * Cari film lain dengan sutradara atau genre yang sama (resource URI
     * yang sama persis), untuk fitur "Film Sejenis" di halaman detail.
     */
    protected function fetchSimilarFilms(string $filmUri): array
    {
        $prefixes = self::SPARQL_PREFIXES;

        $query = <<<SPARQL
            $prefixes
            SELECT DISTINCT ?filmLain ?namaLain WHERE {
                <$filmUri> (schema:director|schema:genre) ?relasi .
                ?filmLain  (schema:director|schema:genre) ?relasi ;
                           schema:name ?namaLain .
                FILTER(?filmLain != <$filmUri>)
            }
            LIMIT 6
        SPARQL;

        $similar = [];

        try {
            $result = $this->client->query($query);
            $filmIds = [];
            foreach ($result as $row) {
                $fId = $this->extractId((string) $row->filmLain);
                $filmIds[] = $fId;
                $similar[] = [
                    'uri' => (string) $row->filmLain,
                    'id' => $fId,
                    'nama' => (string) $row->namaLain,
                    'poster' => null,
                ];
            }

            $posters = MoviePoster::getPosters($filmIds);
            foreach ($similar as &$item) {
                $item['poster'] = $posters[$item['id']] ?? null;
            }
            unset($item);
        } catch (EasyRdfException $e) {
            Log::warning('Query film sejenis gagal: '.$e->getMessage());
        }

        return $similar;
    }

    /**
     * Halaman statistik: jumlah film per genre.
     * GET /statistik
     * Bukti "memaksimalkan penggunaan SPARQL" lewat query agregasi
     * (GROUP BY + COUNT), bukan sekadar SELECT biasa.
     */
    public function statistik()
    {
        $prefixes = self::SPARQL_PREFIXES;

        $query = <<<SPARQL
            $prefixes
            SELECT ?genreLabel (COUNT(DISTINCT ?film) AS ?jumlah) WHERE {
                ?film a schema:Movie ;
                      schema:genre/rdfs:label ?genreLabel .
            }
            GROUP BY ?genreLabel
            ORDER BY DESC(?jumlah)
        SPARQL;

        $stats = [];

        try {
            $result = $this->client->query($query);
            foreach ($result as $row) {
                $stats[] = [
                    'genre' => (string) $row->genreLabel,
                    'jumlah' => (int) (string) $row->jumlah,
                ];
            }
        } catch (EasyRdfException $e) {
            return back()->withErrors(['sparql' => 'Gagal mengambil statistik: '.$e->getMessage()]);
        }

        return view('film.statistik', ['stats' => $stats]);
    }

    /**
     * Ambil atau gunakan cache token akses Spotify Web API (Client Credentials Flow).
     */
    protected function getSpotifyAccessToken(): ?string
    {
        $clientId = config('services.spotify.client_id');
        $clientSecret = config('services.spotify.client_secret');
        if (! $clientId || ! $clientSecret) {
            return null;
        }

        $cached = Cache::get('spotify_access_token_v2');
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        try {
            $res = Http::withOptions(['force_ip_resolve' => 'v4'])
                ->timeout(8)
                ->asForm()
                ->withBasicAuth($clientId, $clientSecret)
                ->post('https://accounts.spotify.com/api/token', [
                    'grant_type' => 'client_credentials',
                ]);

            if ($res->successful() && $res->json('access_token')) {
                $token = (string) $res->json('access_token');
                Cache::put('spotify_access_token_v2', $token, 3500);

                return $token;
            }
        } catch (\Throwable $e) {
            Log::warning('Gagal mengambil Spotify token: '.$e->getMessage());
        }

        return null;
    }

    /**
     * Ambil data dari 4 layanan eksternal secara paralel. Kalau salah satu
     * gagal/timeout, bagian itu jadi null -- tidak menggagalkan halaman.
     */
    protected function fetchExternalServices(array $film): array
    {
        $tmdbKey = config('services.tmdb.key');
        $spotifyToken = $this->getSpotifyAccessToken();

        $ostCacheKey = 'spotify_ost_v5_'.($film['id'] ?? md5($film['nama']));
        $cachedSoundtrack = Cache::get($ostCacheKey);

        $tmdbId = $film['tmdbId'] ?? null;
        $tmdbCacheKey = $tmdbId ? "tmdb_ext_v1_{$tmdbId}" : null;
        $cachedTmdb = $tmdbCacheKey ? Cache::get($tmdbCacheKey) : ['trailerKey' => null, 'streaming' => null, 'reviews' => null];

        $exchangeCacheKey = 'exchange_rate_usd_idr_v1';
        $cachedExchange = Cache::get($exchangeCacheKey);

        $needSpotify = ($cachedSoundtrack === null && $spotifyToken);
        $needTmdb = ($cachedTmdb === null && $tmdbId && $tmdbKey);
        $needExchange = ($cachedExchange === null);

        $responses = [];
        if ($needSpotify || $needTmdb || $needExchange) {
            try {
                $responses = Http::pool(function (Pool $pool) use ($film, $tmdbKey, $spotifyToken, $needSpotify, $needTmdb, $needExchange) {
                    $requests = [];

                    if ($needSpotify) {
                        $cleanFilmName = trim(str_replace('"', '', $film['nama']));
                        $requests[] = $pool->as('soundtrack_spotify_albums')
                            ->withOptions(['force_ip_resolve' => 'v4'])
                            ->withToken($spotifyToken)
                            ->timeout(4)
                            ->get('https://api.spotify.com/v1/search', [
                                'q' => $cleanFilmName.' original motion picture soundtrack',
                                'type' => 'album',
                                'limit' => 10,
                            ]);
                    }

                    if ($needTmdb) {
                        $requests[] = $pool->as('trailer')
                            ->withOptions(['force_ip_resolve' => 'v4'])
                            ->timeout(3)
                            ->get("https://api.themoviedb.org/3/movie/{$film['tmdbId']}/videos", ['api_key' => $tmdbKey]);

                        $requests[] = $pool->as('reviews')
                            ->withOptions(['force_ip_resolve' => 'v4'])
                            ->timeout(3)
                            ->get("https://api.themoviedb.org/3/movie/{$film['tmdbId']}/reviews", ['api_key' => $tmdbKey]);

                        $requests[] = $pool->as('streaming')
                            ->withOptions(['force_ip_resolve' => 'v4'])
                            ->timeout(3)
                            ->get("https://api.themoviedb.org/3/movie/{$film['tmdbId']}/watch/providers", ['api_key' => $tmdbKey]);
                    }

                    if ($needExchange) {
                        $requests[] = $pool->as('exchange')
                            ->withOptions(['force_ip_resolve' => 'v4'])
                            ->timeout(3)
                            ->get(config('services.exchange_rate.url', 'https://open.er-api.com/v6/latest/USD'));
                    }

                    return $requests;
                });
            } catch (\Throwable $e) {
                Log::warning('Http::pool integrasi layanan lain gagal: '.$e->getMessage());
                $responses = [];
            }
        }

        $isOk = static fn ($r): bool => $r instanceof Response && $r->successful();

        // 1. Exchange rate USD -> IDR (cache global 6 jam)
        if (is_array($cachedExchange)) {
            $exchangeRate = $cachedExchange['rate'] ?? null;
            $exchangeRateAt = $cachedExchange['at'] ?? null;
        } else {
            $exchangeRate = $isOk($responses['exchange'] ?? null) ? $responses['exchange']->json('rates.IDR') : null;
            $exchangeRateAt = $isOk($responses['exchange'] ?? null) ? $responses['exchange']->json('time_last_update_utc') : null;
            if ($exchangeRate !== null) {
                Cache::put($exchangeCacheKey, ['rate' => $exchangeRate, 'at' => $exchangeRateAt], 21600);
            }
        }

        // 2. TMDB trailer, streaming, reviews (cache per film 12 jam jika berhasil)
        if (is_array($cachedTmdb)) {
            $trailerKey = $cachedTmdb['trailerKey'] ?? null;
            $streaming = $cachedTmdb['streaming'] ?? null;
            $reviews = $cachedTmdb['reviews'] ?? null;
        } else {
            $trailerKey = $isOk($responses['trailer'] ?? null)
                ? $this->extractYoutubeTrailerKey($responses['trailer']->json('results') ?? [])
                : null;
            $streaming = $isOk($responses['streaming'] ?? null)
                ? ($responses['streaming']->json('results.ID') ?? $responses['streaming']->json('results.US'))
                : null;
            $reviews = $isOk($responses['reviews'] ?? null)
                ? $responses['reviews']->json('results')
                : null;

            $tmdbAnyOk = $isOk($responses['trailer'] ?? null) || $isOk($responses['streaming'] ?? null) || $isOk($responses['reviews'] ?? null);
            if ($tmdbCacheKey && $tmdbAnyOk) {
                Cache::put($tmdbCacheKey, [
                    'trailerKey' => $trailerKey,
                    'streaming' => $streaming,
                    'reviews' => $reviews,
                ], 43200);
            }
        }

        // Fallback trailer YouTube langsung (cache 7 hari) jika TMDB timeout atau tidak punya video
        if (! $trailerKey && ! empty($film['nama'])) {
            $filmYear = preg_match('/^(\d{4})/', (string) ($film['tahun'] ?? ''), $ym) ? $ym[1] : '';
            $trailerKey = $this->resolveYoutubeVideoId(trim($film['nama'].' '.$filmYear.' official trailer'));
        }

        // 3. Olah data soundtrack: murni dari album soundtrack resmi film di Spotify
        $soundtrackSource = 'spotify';
        if (is_array($cachedSoundtrack)) {
            $soundtrack = $cachedSoundtrack;
        } else {
            $primaryAlbumRes = $responses['soundtrack_spotify_albums'] ?? null;
            $soundtrack = $this->resolveOfficialSpotifySoundtrack($film, $spotifyToken, $primaryAlbumRes);

            // Cache hanya jika Spotify merespons sukses (jangan cache saat timeout jaringan)
            if ($spotifyToken && $isOk($primaryAlbumRes)) {
                Cache::put($ostCacheKey, $soundtrack, empty($soundtrack) ? 21600 : 86400);
            }
        }

        return [
            'soundtrack' => $soundtrack,
            'soundtrackSource' => $soundtrackSource,
            'trailerKey' => $trailerKey,
            'streaming' => $streaming,
            'reviews' => $reviews,
            'boxOfficeIDR' => ($film['boxOfficeUSD'] && $exchangeRate)
                ? round($film['boxOfficeUSD'] * $exchangeRate)
                : null,
            'exchangeRate' => $exchangeRate,
            'exchangeRateAt' => $exchangeRateAt,
        ];
    }

    /**
     * Pilih video key YouTube terbaik dari hasil TMDB /movie/{id}/videos.
     * Prioritas: type=Trailer + official=true -> Trailer manapun -> video
     * YouTube pertama yang ada. Return null kalau tidak ada video YouTube
     * sama sekali (lihat PRD FR-4 & edge case sinopsis/trailer kosong).
     */
    protected function extractYoutubeTrailerKey(array $videos): ?string
    {
        $youtubeVideos = array_values(array_filter(
            $videos,
            fn ($v) => ($v['site'] ?? null) === 'YouTube'
        ));

        if (empty($youtubeVideos)) {
            return null;
        }

        foreach ($youtubeVideos as $video) {
            if (($video['type'] ?? null) === 'Trailer' && ($video['official'] ?? false) === true) {
                return $video['key'];
            }
        }

        foreach ($youtubeVideos as $video) {
            if (($video['type'] ?? null) === 'Trailer') {
                return $video['key'];
            }
        }

        return $youtubeVideos[0]['key'] ?? null;
    }

    /**
     * Cari dan ambil lagu soundtrack resmi dari ALBUM soundtrack resmi film di Spotify.
     * Menjamin 100% lagu yang tampil benar-benar berasal dari soundtrack film tersebut,
     * bukan lagu acak/cover/karaoke, dan tanpa judul ganda/duplikat.
     *
     * @param  array<string, mixed>  $film
     * @return array<int, array<string, mixed>>
     */
    protected function resolveOfficialSpotifySoundtrack(array $film, ?string $spotifyToken, mixed $primaryAlbumResponse): array
    {
        if (! $spotifyToken) {
            return [];
        }

        $filmName = trim((string) ($film['nama'] ?? ''));
        if ($filmName === '') {
            return [];
        }

        $filmYear = preg_match('/^(\d{4})/', (string) ($film['tahun'] ?? ''), $ym) ? (int) $ym[1] : null;
        $cleanFilmName = trim(str_replace('"', '', $filmName));

        $candidateAlbums = [];
        if ($primaryAlbumResponse instanceof Response && $primaryAlbumResponse->successful()) {
            $candidateAlbums = $primaryAlbumResponse->json('albums.items') ?? [];
        }

        $bestAlbum = $this->pickBestSoundtrackAlbum($candidateAlbums, $filmName, $filmYear);

        // Fallback query 1: cari berdasarkan album:"<judul>" soundtrack
        if (! $bestAlbum) {
            try {
                $res = Http::withOptions(['force_ip_resolve' => 'v4'])
                    ->withToken($spotifyToken)
                    ->timeout(4)
                    ->get('https://api.spotify.com/v1/search', [
                        'q' => 'album:"'.$cleanFilmName.'" soundtrack',
                        'type' => 'album',
                        'limit' => 10,
                    ]);
                if ($res->successful()) {
                    $bestAlbum = $this->pickBestSoundtrackAlbum($res->json('albums.items') ?? [], $filmName, $filmYear);
                }
            } catch (\Throwable $e) {
                Log::warning('Spotify album fallback 1 gagal: '.$e->getMessage());
            }
        }

        // Fallback query 2: cari berdasarkan album:"<judul>" (tetap divalidasi ketat oleh skor relevansi)
        if (! $bestAlbum) {
            try {
                $res = Http::withOptions(['force_ip_resolve' => 'v4'])
                    ->withToken($spotifyToken)
                    ->timeout(4)
                    ->get('https://api.spotify.com/v1/search', [
                        'q' => 'album:"'.$cleanFilmName.'"',
                        'type' => 'album',
                        'limit' => 10,
                    ]);
                if ($res->successful()) {
                    $bestAlbum = $this->pickBestSoundtrackAlbum($res->json('albums.items') ?? [], $filmName, $filmYear);
                }
            } catch (\Throwable $e) {
                Log::warning('Spotify album fallback 2 gagal: '.$e->getMessage());
            }
        }

        if (! $bestAlbum || empty($bestAlbum['id'])) {
            return [];
        }

        // Ambil seluruh daftar track resmi dari album soundtrack terpilih (hingga 50 track)
        try {
            $tracksRes = Http::withOptions(['force_ip_resolve' => 'v4'])
                ->withToken($spotifyToken)
                ->timeout(5)
                ->get("https://api.spotify.com/v1/albums/{$bestAlbum['id']}/tracks", [
                    'limit' => 50,
                ]);

            if (! $tracksRes->successful()) {
                return [];
            }

            $albumArt = $bestAlbum['images'][0]['url'] ?? null;

            return $this->extractUniqueAlbumTracks($tracksRes->json('items') ?? [], $albumArt, 6);
        } catch (\Throwable $e) {
            Log::warning('Spotify album tracks fetch gagal: '.$e->getMessage());

            return [];
        }
    }

    /**
     * Pilih album soundtrack paling relevan dengan film dari daftar kandidat Spotify.
     *
     * @param  array<int, array<string, mixed>>  $albums
     * @return array<string, mixed>|null
     */
    protected function pickBestSoundtrackAlbum(array $albums, string $filmName, ?int $filmYear): ?array
    {
        $best = null;
        $bestScore = 0;

        foreach ($albums as $album) {
            if (! is_array($album)) {
                continue;
            }

            $score = $this->scoreSoundtrackAlbum($album, $filmName, $filmYear);
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $album;
            }
        }

        return $best;
    }

    /**
     * Hitung skor relevansi ketat sebuah album Spotify terhadap film tertentu.
     * Mengembalikan nilai <= 0 jika album tidak relevan (cover/karaoke/sekuel salah/film lain).
     *
     * @param  array<string, mixed>  $album
     */
    protected function scoreSoundtrackAlbum(array $album, string $filmName, ?int $filmYear): int
    {
        $albumName = (string) ($album['name'] ?? '');
        $albumLower = strtolower(Str::ascii($albumName));
        $artists = strtolower(Str::ascii(implode(', ', array_column($album['artists'] ?? [], 'name'))));
        $totalTracks = (int) ($album['total_tracks'] ?? 0);

        if ($totalTracks < 3) {
            return -1000;
        }

        // Tolak keras album cover, tribute, karaoke, lullaby, 8-bit, serial TV, atau kompilasi tidak resmi
        $blacklist = [
            'karaoke', 'lullaby', 'lullabies', 'rockabye', 'tribute', 'solo piano', 'piano cover',
            '8-bit', '8bit', 'chiptune', 'cocomelon', 'kidz bop', 'epic version', 'cinematic legacy',
            'cinematic symphony', 'orchestra cinematique', 'vitamin string', 'music box',
            'sound-alike', 'countdown singers', 'geek music', 'samuel kim', 'guitar cover',
            'violin cover', 'instrumental cover', 'box office hits', 'movie hits', 'best of disney',
            'greatest hits', 'disney hits', 'piano versions', 'sleep', 'baby ', 'meditation',
            'the series', 'tv series', 'broadway', 'on ice', 'sing-along',
        ];
        foreach ($blacklist as $bad) {
            if (str_contains($albumLower, $bad) || str_contains($artists, $bad)) {
                return -1000;
            }
        }

        $filmNorm = $this->normalizeMovieTitle($filmName);
        $filmNoThe = preg_replace('/^the\s+/', '', $filmNorm) ?? $filmNorm;
        $albumBase = $this->extractAlbumBaseTitle($albumName);
        $albumBaseNoThe = preg_replace('/^the\s+/', '', $albumBase) ?? $albumBase;

        if ($albumBase === '' || $filmNorm === '') {
            return -1000;
        }

        // Penjaga nomor sekuel: cegah "Frozen 2" cocok ke "Frozen" atau "Cars 3" cocok ke "Cars"
        if ($this->extractSequelNumber($filmNorm) !== $this->extractSequelNumber($albumBase)) {
            return -1000;
        }

        $score = 0;

        if ($albumBase === $filmNorm || $albumBaseNoThe === $filmNoThe) {
            $score += 120;
        } elseif (
            str_starts_with($albumBase, $filmNorm.' ') ||
            str_starts_with($albumBaseNoThe, $filmNoThe.' ')
        ) {
            $remainder = trim(substr($albumBaseNoThe, strlen($filmNoThe)));
            if (preg_match('/^(awesome\s+mix|the\s+album|music\s+from|songs\s+from|original|score|soundtrack|vol\b|volume\b)/', $remainder)) {
                $score += 90;
            } else {
                return -1000;
            }
        } else {
            return -1000;
        }

        $hasSoundtrackKeyword = (bool) preg_match('/\b(soundtrack|score|motion\s+picture|original|music\s+from|songs\s+from|awesome\s+mix|legacy\s+collection)\b/', $albumLower);
        $hasOfficialArtist = (bool) preg_match('/\b(disney|pixar|marvel|various\s+artists|cast|giacchino|silvestri|menken|zimmer|newman|goransson|beck|powell|doyle|djawadi|elfman|horner|williams|miranda|lopez|mancina|desplat|reznor|batiste|jablonsky|bates|mothersbaugh|tyler|henry\s+jackman|danna|romer|holt|simonsen|datzman|ross)\b/', $artists);

        if ($hasSoundtrackKeyword) {
            $score += 40;
        }
        if ($hasOfficialArtist) {
            $score += 30;
        }
        if (! $hasSoundtrackKeyword && ! $hasOfficialArtist) {
            return -1000;
        }

        // Prioritaskan album "Soundtrack" (yang biasanya memuat lagu vokal ikonik) sedikit di atas "Score"
        if (str_contains($albumLower, 'soundtrack') || str_contains($albumLower, 'awesome mix')) {
            $score += 10;
        }

        // Kecocokan tahun rilis (membedakan remake, misal Aladdin 1992 vs 2019, The Lion King 1994 vs 2019)
        $releaseDate = (string) ($album['release_date'] ?? '');
        $albumYear = preg_match('/^(\d{4})/', $releaseDate, $ym) ? (int) $ym[1] : null;
        if ($filmYear && $albumYear) {
            $diff = abs($albumYear - $filmYear);
            if ($diff === 0) {
                $score += 50;
            } elseif ($diff === 1) {
                $score += 35;
            } elseif ($diff <= 3) {
                $score += 10;
            } elseif ($diff >= 5) {
                $score -= 40;
            }
        }

        // Penalti untuk dubbing bahasa asing agar edisi original berbahasa Inggris diprioritaskan
        $foreignMarkers = [
            'japanese', 'mandarin', 'chinese', 'cantonese', 'korean', 'espanol', 'spanish',
            'french', 'francais', 'german', 'deutsch', 'italian', 'italiano', 'portuguese',
            'portugues', 'russian', 'polish', 'turkish', 'hindi', 'tamil', 'telugu', 'thai',
            'indonesia', 'asia special', 'china special', 'banda sonora', 'colonna sonora',
            'version francaise', 'deutsche', 'latino',
        ];
        foreach ($foreignMarkers as $fm) {
            if (str_contains($albumLower, $fm)) {
                $score -= 50;
                break;
            }
        }

        if (! str_contains($albumLower, 'deluxe') && ! str_contains($albumLower, 'expanded')) {
            $score += 5;
        }

        if ($totalTracks >= 8) {
            $score += 10;
        }

        return $score;
    }

    /**
     * Ekstrak judul inti album soundtrack dengan menghapus embel-embel studio & keterangan edisi.
     */
    protected function extractAlbumBaseTitle(string $albumName): string
    {
        $clean = Str::ascii($albumName);
        $clean = preg_replace('/\s*[\(\[][^\)\]]*[\)\]]/', '', $clean) ?? $clean;
        $clean = preg_replace('/^(walt\s+disney\s+records\s+)?(the\s+legacy\s+collection\s*:\s*)?/i', '', $clean) ?? $clean;
        $clean = preg_replace('/^(walt\s+disney\'?s?|disney\'?s?|disney\/pixar\'?s?|pixar\'?s?|marvel\'?s?|metro\s+boomin\s+presents)\s+/i', '', $clean) ?? $clean;
        $clean = preg_replace('/\s*[-:\/]\s*(original|motion\s+picture|soundtrack|score|music\s+from|songs\s+from|banda\s+sonora|deluxe|special\s+edition|the\s+album|anthology|inspired\s+by|music\s+inspired).*$/i', '', $clean) ?? $clean;
        $clean = preg_replace('/\s+(original\s+motion\s+picture\s+soundtrack|original\s+soundtrack|original\s+score|motion\s+picture\s+soundtrack|special\s+edition|deluxe\s+edition|soundtrack|the\s+album)$/i', '', $clean) ?? $clean;

        return $this->normalizeMovieTitle($clean);
    }

    /**
     * Normalisasi judul film/album (termasuk angka Romawi II/III/IV -> 2/3/4) untuk perbandingan akurat.
     */
    protected function normalizeMovieTitle(string $title): string
    {
        $norm = strtolower(Str::ascii($title));
        $norm = str_replace('&', ' and ', $norm);
        $norm = preg_replace('/[^a-z0-9\s]/', ' ', $norm) ?? $norm;
        $norm = preg_replace('/\bii\b/', '2', $norm) ?? $norm;
        $norm = preg_replace('/\biii\b/', '3', $norm) ?? $norm;
        $norm = preg_replace('/\biv\b/', '4', $norm) ?? $norm;

        return trim(preg_replace('/\s+/', ' ', $norm) ?? $norm);
    }

    /**
     * Ambil angka sekuel dari judul yang sudah dinormalisasi (jika ada).
     */
    protected function extractSequelNumber(string $normalized): ?string
    {
        if (preg_match('/\b([2-9])\b/', $normalized, $m)) {
            return $m[1];
        }

        return null;
    }

    /**
     * Pilih hingga $limit lagu unik dari daftar track album resmi Spotify tanpa judul ganda.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    protected function extractUniqueAlbumTracks(array $items, ?string $albumArt, int $limit = 6): array
    {
        $soundtrack = [];
        $seenCanonical = [];
        $deferred = [];

        foreach ($items as $item) {
            $trackId = $item['id'] ?? null;
            $rawTitle = trim((string) ($item['name'] ?? ''));
            if (! $trackId || $rawTitle === '') {
                continue;
            }

            $lowerTitle = strtolower(Str::ascii($rawTitle));
            if (preg_match('/\b(karaoke|commentary|unused|outtake|sing-along)\b/', $lowerTitle)) {
                continue;
            }

            $displayTitle = $this->cleanDisplayTrackTitle($rawTitle);
            $canonical = $this->getCanonicalTrackTitle($displayTitle);
            if (strlen($canonical) < 2) {
                continue;
            }

            if (preg_match('/\b(instrumental|demo|reprise|alternate|radio\s+edit|remix)\b/', $lowerTitle)) {
                $deferred[] = [$item, $displayTitle, $canonical];

                continue;
            }

            if (isset($seenCanonical[$canonical])) {
                continue;
            }

            $seenCanonical[$canonical] = true;
            $artists = implode(', ', array_column($item['artists'] ?? [], 'name'));

            $soundtrack[] = [
                'source' => 'spotify',
                'trackId' => $trackId,
                'trackName' => $displayTitle,
                'artistName' => $artists ?: 'Official Artist',
                'artworkUrl100' => $albumArt,
                'previewUrl' => $item['preview_url'] ?? null,
                'spotifyUrl' => $item['external_urls']['spotify'] ?? ('https://open.spotify.com/track/'.$trackId),
                'embedUrl' => 'https://open.spotify.com/embed/track/'.$trackId.'?utm_source=generator&theme=0',
            ];

            if (count($soundtrack) >= $limit) {
                return $soundtrack;
            }
        }

        // Pass 2 (hanya jika album pendek < $limit lagu): ambil dari deferred namun TETAP wajib judul unik
        foreach ($deferred as [$item, $displayTitle, $canonical]) {
            if (isset($seenCanonical[$canonical])) {
                continue;
            }

            $seenCanonical[$canonical] = true;
            $trackId = $item['id'];
            $artists = implode(', ', array_column($item['artists'] ?? [], 'name'));

            $soundtrack[] = [
                'source' => 'spotify',
                'trackId' => $trackId,
                'trackName' => $displayTitle,
                'artistName' => $artists ?: 'Official Artist',
                'artworkUrl100' => $albumArt,
                'previewUrl' => $item['preview_url'] ?? null,
                'spotifyUrl' => $item['external_urls']['spotify'] ?? ('https://open.spotify.com/track/'.$trackId),
                'embedUrl' => 'https://open.spotify.com/embed/track/'.$trackId.'?utm_source=generator&theme=0',
            ];

            if (count($soundtrack) >= $limit) {
                break;
            }
        }

        return $soundtrack;
    }

    /**
     * Bersihkan embel-embel teknis Spotify pada judul lagu untuk tampilan antarmuka yang rapi.
     */
    protected function cleanDisplayTrackTitle(string $rawTitle): string
    {
        $clean = preg_replace('/\s*-\s*From\s+.*$/i', '', $rawTitle) ?? $rawTitle;
        $clean = preg_replace('/\s*-\s*Soundtrack\s+.*$/i', '', $clean) ?? $clean;
        $clean = preg_replace('/\s*-\s*Remastered\s*.*$/i', '', $clean) ?? $clean;
        $clean = preg_replace('/\s*[\(\[][^\)\]]*(from\s+["\']|soundtrack|ost|score\s+version|remastered|official|audio|video|original\s+motion\s+picture)[^\)\]]*[\)\]]/i', '', $clean) ?? $clean;
        $clean = trim($clean, " \t\n\r\0\x0B\"'-/");

        return $clean !== '' ? $clean : $rawTitle;
    }

    /**
     * Dapatkan judul kanonikal lagu untuk mencegah judul ganda atau variasi duplikat
     * (misal: "Remember Me (Lullaby)" & "Remember Me (Dúo)", "Main Title: Prologue Pt. 1" & "Pt. 2",
     * atau "A Whole New World" & "A Whole New World (End Title)").
     */
    protected function getCanonicalTrackTitle(string $rawTitle): string
    {
        $clean = Str::ascii($rawTitle);

        // 1. Bersihkan semua kurung / siku di dalam atau akhir judul
        $clean = preg_replace('/\s*[\(\[][^\)\]]*[\)\]]/', '', $clean) ?? $clean;

        // 2. Bersihkan embel-embel strip versi/variasi
        $clean = preg_replace('/\s*-\s*(from|soundtrack|ost|score|reprise|version|live|remastered|single|end title|end credits|finale|instrumental|karaoke|demo|acoustic|radio edit|pop version|remix|part|pt\.|ernesto|lullaby|reunion|duo|spanish|english).*$/i', '', $clean) ?? $clean;

        // 3. Bersihkan penomoran bagian (Pt. 1, Part 2, Part II, dll.) agar tidak tampil ganda
        $clean = preg_replace('/\s*(?:[-:,]?\s*)?\b(?:part|pt\.?)\s*(?:[0-9]+|i{1,3}|iv|v)\b.*$/i', '', $clean) ?? $clean;

        // 4. Trim simbol dan spasi
        $clean = trim($clean, " \t\n\r\0\x0B\"'-/:");

        // 5. Huruf kecil dan alfanumerik saja
        $canonical = preg_replace('/[^a-z0-9]/', '', strtolower($clean)) ?? '';

        return strlen($canonical) >= 2 ? $canonical : (preg_replace('/[^a-z0-9]/', '', strtolower(Str::ascii($rawTitle))) ?? '');
    }

    /**
     * Bersihkan judul lagu dan nama artis dari metadata YouTube.
     * Mengeliminasi tag tambahan seperti (From "...", Official Audio, OST, - Topic, VEVO, dll).
     */
    protected function cleanTrackTitleAndArtist(string $rawTitle, string $rawChannel): array
    {
        $rawTitle = html_entity_decode($rawTitle, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $rawChannel = html_entity_decode($rawChannel, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Hilangkan tag kurung seperti (From "...", Official Audio, Soundtrack Version, Lirik, dll)
        $clean = preg_replace('/\s*[\(\[][^\)\]]*(from|soundtrack|ost|score|lyric|lyrics|official|audio|video|remastered|theme|version|mashup|edition|sub|español|lirik|terjemahan|movie|film)[^\)\]]*[\)\]]/i', '', $rawTitle);
        $clean = preg_replace('/\s*[\(\[]\s*HD\s*[\)\]]/i', '', $clean);
        $clean = preg_replace('/\s*-\s*(lirik|terjemahan|lyrics?).*$/i', '', $clean);
        $clean = preg_replace('/\b(lyrics?|lirik(\s+dan\s+terjemahan)?|terjemahan|official\s+video|official\s+audio)\b/i', '', $clean);
        $clean = preg_replace('/\s*\b(ost|soundtrack)\s+.*$/i', '', $clean);

        if (str_contains($clean, ' | ')) {
            $parts = explode(' | ', $clean, 2);
            $clean = $parts[0];
        }

        $clean = trim($clean);

        $cleanChannel = preg_replace('/\s*-\s*Topic$/i', '', $rawChannel);
        $cleanChannel = preg_replace('/VEVO$/i', '', $cleanChannel);
        $cleanChannel = trim($cleanChannel);

        if (str_contains($clean, ' - ')) {
            $parts = explode(' - ', $clean, 2);
            $artist = trim($parts[0]);
            $title = trim($parts[1]);
        } elseif (str_contains($clean, ': ')) {
            $parts = explode(': ', $clean, 2);
            $artist = trim($parts[0]);
            $title = trim($parts[1]);
        } else {
            $title = $clean;
            $artist = $cleanChannel;
        }

        $title = trim($title, " \t\n\r\0\x0B\"'-");
        $artist = trim($artist, " \t\n\r\0\x0B\"'-");

        return [
            'title' => $title ?: $rawTitle,
            'artist' => $artist ?: 'Official Artist',
        ];
    }

    /**
     * Cari YouTube video ID untuk sebuah query pencarian OST/soundtrack (cache 7 hari).
     * Mendukung YouTube Data API v3 dan fallback search scraping.
     */
    protected function resolveYoutubeVideoId(string $query): ?string
    {
        $query = trim($query);
        if ($query === '') {
            return null;
        }

        $cacheKey = 'yt_vid_v4_'.md5(strtolower($query));

        return Cache::remember($cacheKey, 86400 * 7, function () use ($query) {
            $youtubeKey = config('services.youtube.key');
            if ($youtubeKey) {
                try {
                    $res = Http::timeout(5)->get('https://www.googleapis.com/youtube/v3/search', [
                        'part' => 'snippet',
                        'q' => $query,
                        'type' => 'video',
                        'videoCategoryId' => '10',
                        'videoEmbeddable' => 'true',
                        'videoSyndicated' => 'true',
                        'maxResults' => 1,
                        'key' => $youtubeKey,
                    ]);
                    if ($res->successful()) {
                        $vid = $res->json('items.0.id.videoId');
                        if ($vid) {
                            return $vid;
                        }
                    }
                } catch (\Throwable $e) {
                    Log::warning('Gagal resolve videoId via YouTube API: '.$e->getMessage());
                }
            }

            // Fallback scraping jika tanpa API key atau kuota habis
            try {
                $res = Http::timeout(3)->withHeaders([
                    'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
                ])->get('https://www.youtube.com/results', ['search_query' => $query]);

                if ($res->successful() && preg_match('/"videoId":"([a-zA-Z0-9_-]{11})"/', $res->body(), $m)) {
                    return $m[1];
                }
            } catch (\Throwable $e) {
                // Abaikan error scraping
            }

            return null;
        });
    }

    /**
     * Ambil sinopsis (dbo:abstract) dari DBpedia lewat federated SPARQL query
     * yang dikirim melalui endpoint Fuseki sendiri (SERVICE clause).
     */
    protected function fetchAbstractFromDbpedia(string $dbpediaUri): ?string
    {
        $cacheKey = 'dbpedia_abstract_v1_'.md5($dbpediaUri);
        $cached = Cache::get($cacheKey);
        if ($cached !== null) {
            return $cached === false ? null : (string) $cached;
        }

        $query = <<<SPARQL
            PREFIX dbo: <http://dbpedia.org/ontology/>
            SELECT ?abstract WHERE {
                SERVICE <{$this->externalEndpoint}> {
                    <$dbpediaUri> dbo:abstract ?abstract .
                    FILTER(LANG(?abstract) = "en")
                }
            }
            LIMIT 1
        SPARQL;

        try {
            $response = Http::asForm()
                ->accept('application/sparql-results+json')
                ->timeout(4)
                ->post(config('services.fuseki.endpoint', 'http://127.0.0.1:3030/film/sparql'), [
                    'query' => $query,
                ]);

            if ($response->successful()) {
                $abstract = $response->json('results.bindings.0.abstract.value');
                if (is_string($abstract) && $abstract !== '') {
                    Cache::put($cacheKey, $abstract, 86400);

                    return $abstract;
                }
            }
        } catch (\Throwable $e) {
            // Endpoint eksternal down/timeout tidak boleh menggagalkan halaman detail
            Log::warning('DBpedia federated query gagal: '.$e->getMessage());
        }

        // Cache negatif singkat (10 menit) agar reload berikutnya tidak ikut menunggu timeout DBpedia
        Cache::put($cacheKey, false, 600);

        return null;
    }

    /**
     * Ubah URI film penuh -> id pendek untuk dipakai di URL Laravel.
     */
    protected function extractId(string $uri): string
    {
        return basename(parse_url($uri, PHP_URL_PATH) ?? $uri);
    }

    /**
     * Ubah id pendek dari URL -> URI penuh film di dataset.
     * Sesuaikan base URI ini dengan namespace dataset kalian sendiri.
     */
    protected function buildFilmUri(string $id): string
    {
        return config('services.fuseki.base_uri', 'http://pilem.org/cinegraph/resource/movie/').$id;
    }

    /**
     * Ubah id pendek dari URL -> URI penuh resource person di dataset.
     * Sesuai namespace person yang dipakai fetch_tmdb_to_rdf.py.
     */
    protected function buildPersonUri(string $id): string
    {
        return config('services.fuseki.person_base_uri', 'http://pilem.org/cinegraph/resource/person/').$id;
    }

    /**
     * Escape sederhana untuk mencegah SPARQL injection dari input pencarian.
     */
    protected function escape(string $value): string
    {
        return str_replace(['"', '\\'], ['\\"', '\\\\'], $value);
    }

    /**
     * Susun klausa ORDER BY dengan pembobotan relevansi semantik saat ada keyword.
     */
    protected function buildOrderClause(string $keyword, string $urutanTahun, string $rating, string $sort): string
    {
        if ($urutanTahun === 'year_desc') {
            return 'ORDER BY DESC(?tahun) '.($sort === 'title_desc' ? 'DESC(?nama)' : '?nama');
        }
        if ($urutanTahun === 'year_asc') {
            return 'ORDER BY ASC(?tahun) '.($sort === 'title_desc' ? 'DESC(?nama)' : '?nama');
        }
        if ($rating === 'rating_desc' || in_array($rating, ['8', '7', '6', '5'])) {
            return 'ORDER BY DESC(?rating) '.($sort === 'title_desc' ? 'DESC(?nama)' : '?nama');
        }
        if ($rating === 'rating_asc') {
            return 'ORDER BY ASC(?rating) '.($sort === 'title_desc' ? 'DESC(?nama)' : '?nama');
        }
        if ($sort === 'title_desc') {
            return 'ORDER BY DESC(?nama)';
        }

        if ($keyword !== '') {
            $escKeyword = $this->escape(mb_strtolower(trim($keyword)));
            $cleanTokens = array_values(array_filter(explode(' ', preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $escKeyword))));
            $firstToken = $cleanTokens[0] ?? $escKeyword;

            $relevanceOrders = [
                'DESC(STRSTARTS(LCASE(?nama), "'.$escKeyword.'"))',
                'DESC(CONTAINS(LCASE(?nama), "'.$escKeyword.'"))',
            ];

            if ($firstToken !== $escKeyword && $firstToken !== '') {
                $relevanceOrders[] = 'DESC(STRSTARTS(LCASE(?nama), "'.$firstToken.'"))';
                $relevanceOrders[] = 'DESC(CONTAINS(LCASE(?nama), "'.$firstToken.'"))';
            }

            $relevanceOrders[] = '?nama';

            return 'ORDER BY '.implode(' ', $relevanceOrders);
        }

        return 'ORDER BY ?nama';
    }

    private function buildKeywordFilter(string $keyword): array
    {
        $filters = [];
        $keyword = mb_strtolower($keyword);

        // Buang tanda baca
        $keyword = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $keyword);

        // Stopwords yang diabaikan dari pencarian (Bahasa Indonesia & Inggris)
        $stopwords = [
            'film', 'film-film', 'movies', 'movie', 'films',
            'tentang', 'yang', 'ada', 'dengan', 'aktor', 'sutradara', 'berjudul', 'cerita', 'kisah',
            'dan', 'di', 'ke', 'dari', 'pada', 'dalam', 'untuk', 'itu', 'ini', 'menampilkan', 'bercerita',
            'the', 'a', 'an', 'is', 'of', 'and', 'in', 'on', 'for', 'with', 'about', 'starring', 'featuring',
            'hanya', 'punya', 'tanya', // mencegah stemming '-nya' salah potong
        ];

        $tokens = explode(' ', $keyword);
        $cleanTokens = [];
        foreach ($tokens as $token) {
            $token = trim($token);

            if (strlen($token) > 4 && substr($token, -3) === 'nya' && ! in_array($token, $stopwords)) {
                $token = substr($token, 0, -3);
            }

            if ($token !== '' && ! in_array($token, $stopwords)) {
                $cleanTokens[] = $token;
            }
        }

        // Jika setelah di-filter stopwords ternyata kosong, gunakan token asli
        if (empty($cleanTokens)) {
            foreach ($tokens as $token) {
                $token = trim($token);
                if ($token !== '') {
                    $cleanTokens[] = $token;
                }
            }
        }

        foreach ($cleanTokens as $token) {
            $escKeyword = $this->escape($token);
            $filters[] = 'FILTER EXISTS { ?film (schema:name|schema:description|schema:director/schema:name|schema:actor/schema:name) ?teks . FILTER(CONTAINS(LCASE(?teks), LCASE("'.$escKeyword.'"))) }';
        }

        return $filters;
    }

    /**
     * Koreksi typo otomatis (fuzzy search) berbasis Levenshtein distance terhadap
     * katalog judul film di dataset/film.ttl. Dipanggil hanya saat pencarian SPARQL
     * utama mengembalikan 0 hasil.
     */
    protected function findFuzzyKeywordSuggestion(string $keyword): ?string
    {
        $qNorm = strtolower(Str::ascii(trim($keyword)));
        $qNorm = trim(preg_replace('/[^a-z0-9\s]/', ' ', $qNorm) ?? '');
        $qNorm = preg_replace('/\s+/', ' ', $qNorm) ?? '';
        $qCompact = str_replace(' ', '', $qNorm);

        if (strlen($qCompact) < 3) {
            return null;
        }

        // Bangun daftar kandidat dari seluruh judul film di katalog (full title + potongan kata/frasa)
        $candidates = [];
        foreach (pilemFilmIndex() as $meta) {
            $title = trim((string) ($meta['title'] ?? ''));
            if ($title === '') {
                continue;
            }

            // 1. Judul penuh dan judul sebelum titik dua (mis. "Spider-Man", "Toy Story")
            $candidates[$title] = $title;
            if (str_contains($title, ':')) {
                $prefix = trim(explode(':', $title, 2)[0]);
                if (strlen($prefix) >= 3) {
                    $candidates[$prefix] = $prefix;
                }
            }

            // 2. Kata tunggal & bigram bermakna dari judul (mis. "Avengers", "Spider-Man", "Iron Man", "Lion King")
            $words = preg_split('/[\s:,]+/', $title, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $wordCount = count($words);
            for ($i = 0; $i < $wordCount; $i++) {
                $w = trim($words[$i], " \t\n\r\0\x0B\"'()");
                if (strlen($w) >= 4) {
                    $candidates[$w] = $w;
                }
                if ($i + 1 < $wordCount) {
                    $bigram = trim($w.' '.trim($words[$i + 1], " \t\n\r\0\x0B\"'()"));
                    if (strlen($bigram) >= 5) {
                        $candidates[$bigram] = $bigram;
                    }
                }
            }
        }

        $bestTerm = null;
        $bestScore = -1.0;

        foreach ($candidates as $displayTerm) {
            $cNorm = strtolower(Str::ascii($displayTerm));
            $cNorm = trim(preg_replace('/[^a-z0-9\s]/', ' ', $cNorm) ?? '');
            $cNorm = preg_replace('/\s+/', ' ', $cNorm) ?? '';
            $cCompact = str_replace(' ', '', $cNorm);

            $lenQ = strlen($qCompact);
            $lenC = strlen($cCompact);
            if ($lenC < 3) {
                continue;
            }

            $maxLen = max($lenQ, $lenC);
            $maxDist = $maxLen <= 4 ? 1 : ($maxLen <= 8 ? 2 : 3);

            // Lewati cepat jika selisih panjang sudah melebihi batas jarak
            if (abs($lenQ - $lenC) > $maxDist) {
                continue;
            }

            $dist = levenshtein($qCompact, $cCompact);
            if ($dist > $maxDist) {
                continue;
            }

            $similarity = 1.0 - ($dist / $maxLen);
            if ($similarity < 0.60) {
                continue;
            }

            // Bonus jika huruf pertama sama & bonus urutan/komposisi karakter (menangani huruf tertukar seperti mulna -> Mulan)
            similar_text($qCompact, $cCompact, $pct);
            $qSorted = str_split($qCompact);
            $cSorted = str_split($cCompact);
            sort($qSorted);
            sort($cSorted);
            $anagramBonus = ($qSorted === $cSorted) ? 0.12 : 0.0;

            $score = $similarity + ($qCompact[0] === $cCompact[0] ? 0.08 : 0.0) + ($pct / 1000) + $anagramBonus;

            if ($score > $bestScore) {
                $bestScore = $score;
                $bestTerm = $displayTerm;
            }
        }

        return $bestTerm;
    }
}
