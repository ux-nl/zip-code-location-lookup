<?php

use Baspa\ZipCodeLocationLookup\Exceptions\AddressNotFoundException;
use Baspa\ZipCodeLocationLookup\ZipCodeLocationLookup;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Psr\Log\LoggerInterface;

beforeEach(function () {
    config()->set('services.postcode_tech.api_key', 'postcode-tech-key');
    config()->set('services.google.api_key', 'google-key');
});

/**
 * @return array<string, mixed>
 */
function postcodeTechAddress(): array
{
    return [
        'postcode' => '4921JN',
        'number' => 20,
        'street' => 'Zilverschoon',
        'city' => 'Made',
        'municipality' => 'Drimmelen',
        'province' => 'Noord-Brabant',
        'geo' => ['lat' => 51.6775, 'lon' => 4.7817],
    ];
}

/**
 * A Geocoding response for a bare postcode: a centroid with no `route`
 * component, which is what pushes the lookup into its recovery strategies.
 *
 * @return array<string, mixed>
 */
function postcodeCentroid(): array
{
    return ['status' => 'OK', 'results' => [[
        'formatted_address' => '4921 JN Made, Netherlands',
        'geometry' => ['location' => ['lat' => 51.6780824, 'lng' => 4.7815545]],
        'address_components' => [
            ['long_name' => '4921 JN', 'short_name' => '4921 JN', 'types' => ['postal_code']],
            ['long_name' => 'Made', 'short_name' => 'Made', 'types' => ['locality', 'political']],
            ['long_name' => 'Netherlands', 'short_name' => 'NL', 'types' => ['country', 'political']],
        ],
    ]]];
}

/**
 * @return array<string, mixed>
 */
function streetAddress(string $street, string $city, string $number, string $postalCode, float $latitude, float $longitude): array
{
    return ['status' => 'OK', 'results' => [[
        'formatted_address' => "$street $number, $postalCode $city, Netherlands",
        'geometry' => ['location' => ['lat' => $latitude, 'lng' => $longitude]],
        'address_components' => [
            ['long_name' => $number, 'short_name' => $number, 'types' => ['street_number']],
            ['long_name' => $street, 'short_name' => $street, 'types' => ['route']],
            // Deliberately not first in the list: the parser must scan every
            // type, not only `types[0]`.
            ['long_name' => $city, 'short_name' => $city, 'types' => ['political', 'locality']],
            ['long_name' => 'Drimmelen', 'short_name' => 'Drimmelen', 'types' => ['administrative_area_level_2', 'political']],
            ['long_name' => 'Noord-Brabant', 'short_name' => 'NB', 'types' => ['administrative_area_level_1', 'political']],
            ['long_name' => 'Netherlands', 'short_name' => 'NL', 'types' => ['country', 'political']],
            ['long_name' => $postalCode, 'short_name' => $postalCode, 'types' => ['postal_code']],
        ],
    ]]];
}

it('resolves a postcode and house number through postcode.tech', function () {
    Http::fake(['postcode.tech/*' => Http::response(postcodeTechAddress())]);

    expect((new ZipCodeLocationLookup)->lookup('4921JN', 20))->toBe([
        'street' => 'Zilverschoon',
        'houseNumber' => 20,
        'postcode' => '4921JN',
        'city' => 'Made',
        'municipality' => 'Drimmelen',
        'province' => 'Noord-Brabant',
        'country' => 'NLD',
        'lat' => 51.6775,
        'lng' => 4.7817,
    ]);

    Http::assertSent(fn ($request) => str_contains($request->url(), 'postcode.tech/api/v1/postcode/full')
        && str_contains($request->url(), 'postcode=4921JN')
        && str_contains($request->url(), 'number=20'));

    // Postcode.tech answers completely, so Google is not needed at all.
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'googleapis.com'));
});

it('normalises the postal code before querying', function (string $input) {
    Http::fake(['postcode.tech/*' => Http::response(postcodeTechAddress())]);

    (new ZipCodeLocationLookup)->lookup($input, 20);

    Http::assertSent(fn ($request) => str_contains($request->url(), 'postcode=4921JN'));
})->with(['4921JN', '4921 JN', '4921jn', ' 4921 jn ']);

it('keeps the postcode in the geocoding query when postcode.tech has no coordinates', function () {
    Http::fake([
        'postcode.tech/*' => Http::response(['street' => 'Zilverschoon', 'city' => 'Made']),
        'maps.googleapis.com/*' => Http::response(streetAddress('Zilverschoon', 'Made', '20', '4921 JN', 51.6775, 4.7817)),
    ]);

    expect((new ZipCodeLocationLookup)->lookup('4921 JN', 20))->toMatchArray([
        'city' => 'Made',
        'lat' => 51.6775,
        'lng' => 4.7817,
    ]);

    Http::assertSent(fn ($request) => str_contains($request->url(), 'geocode/json')
        && str_contains(urldecode($request->url()), 'Zilverschoon 20, 4921JN Made')
        && str_contains(urldecode($request->url()), 'country:NL'));
});

it('does not double URL-encode the geocoding query', function () {
    Http::fake([
        'postcode.tech/*' => Http::response(['street' => 'Zilverschoon', 'city' => 'Made']),
        'maps.googleapis.com/*' => Http::response(streetAddress('Zilverschoon', 'Made', '20', '4921 JN', 51.6775, 4.7817)),
    ]);

    (new ZipCodeLocationLookup)->lookup('4921JN', 20);

    // urlencode() on top of the client's own encoding turned the separators
    // into literal "+" and "%2C" text inside the address.
    Http::assertSent(fn ($request) => str_contains($request->url(), 'geocode/json')
        && ! str_contains($request->url(), '%2B')
        && ! str_contains($request->url(), '%252C'));
});

it('skips postcode.tech for a postal code that is not Dutch', function () {
    Http::fake(['maps.googleapis.com/*' => Http::response(streetAddress('Zilverschoon', 'Made', '20', '4921 JN', 51.6775, 4.7817))]);

    (new ZipCodeLocationLookup)->lookup('W1A 1AA', 20);

    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'postcode.tech'));
});

it('reports an unknown combination instead of falling back to geocoding', function () {
    // Regression: na een 404 viel de lookup terug op Google, en dat "vond" voor
    // een niet-bestaand huisnummer altijd iets — 1012JS 999 werd de Dam in
    // Amsterdam, 9423PE gaf wisselend Hoogersmilde of Geeuwenbrug.
    Http::fake([
        'postcode.tech/*' => Http::response(['message' => 'No result for this combination.'], 404),
        'maps.googleapis.com/*' => Http::response(streetAddress('Zilverschoon', 'Made', '20', '4921 JN', 51.6775, 4.7817)),
    ]);

    expect(fn () => (new ZipCodeLocationLookup)->lookup('4921 JN', 999))
        ->toThrow(AddressNotFoundException::class, 'No address found for postcode 4921JN and house number 999');

    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'googleapis.com'));
});

it('reports a house number outside the Dutch range without asking anyone', function (int $number) {
    // Regression: Postcode.tech antwoordt buiten 1-99999 met een 500. Die telde
    // als storing, en dan maakte Google van 6511EV 0 en 6511EV 404404 alsnog
    // de Nassausingel in Nijmegen.
    Http::fake([
        'postcode.tech/*' => Http::response(['message' => 'Server Error'], 500),
        'maps.googleapis.com/*' => Http::response(streetAddress('Nassausingel', 'Nijmegen', '1', '6511 EV', 51.8427, 5.8581)),
    ]);

    expect(fn () => (new ZipCodeLocationLookup)->lookup('6511EV', $number))
        ->toThrow(AddressNotFoundException::class, "No address found for postcode 6511EV and house number $number");

    Http::assertNothingSent();
})->with([0, -1, 100000, 404404]);

it('still asks postcode.tech for the highest Dutch house number', function () {
    Http::fake(['postcode.tech/*' => Http::response(['message' => 'No result for this combination.'], 404)]);

    expect(fn () => (new ZipCodeLocationLookup)->lookup('6511EV', 99999))
        ->toThrow(AddressNotFoundException::class);

    Http::assertSent(fn ($request) => str_contains($request->url(), 'number=99999'));
});

it('keeps an unknown combination catchable as an invalid argument', function () {
    // Bestaande aanroepers vangen InvalidArgumentException af.
    Http::fake(['postcode.tech/*' => Http::response(['message' => 'No result for this combination.'], 404)]);

    expect(fn () => (new ZipCodeLocationLookup)->lookup('4921JN', 999))
        ->toThrow(InvalidArgumentException::class);
});

it('falls back to geocoding when postcode.tech cannot be reached', function () {
    Http::fake([
        'postcode.tech/*' => fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
        'maps.googleapis.com/*' => Http::response(streetAddress('Zilverschoon', 'Made', '20', '4921 JN', 51.6775, 4.7817)),
    ]);

    expect((new ZipCodeLocationLookup)->lookup('4921JN', 20))->toMatchArray([
        'street' => 'Zilverschoon',
        'city' => 'Made',
        'municipality' => 'Drimmelen',
        'province' => 'Noord-Brabant',
        'country' => 'NLD',
    ]);
});

it('falls back to geocoding when postcode.tech is unreachable', function () {
    Http::fake([
        'postcode.tech/*' => Http::response('gateway timeout', 504),
        'maps.googleapis.com/*' => Http::response(streetAddress('Zilverschoon', 'Made', '20', '4921 JN', 51.6775, 4.7817)),
    ]);

    expect((new ZipCodeLocationLookup)->lookup('4921JN', 20)['city'])->toBe('Made');
});

it('keeps the postcode when recovering a street name through reverse geocoding', function () {
    // Regression: this recovery path rebuilt the query as "street + number +
    // city" without the postcode. Dutch street names repeat, so
    // "Zilverschoon 20, Made" resolved to Zilverschoon in Apeldoorn.
    Http::fake(function ($request) {
        $url = urldecode($request->url());

        return match (true) {
            str_contains($url, 'postcode.tech') => Http::response('service unavailable', 503),
            str_contains($url, 'findplacefromtext') => Http::response(['status' => 'ZERO_RESULTS', 'candidates' => []]),
            str_contains($url, 'latlng=') => Http::response(streetAddress('Zilverschoon', 'Made', '10', '4921 JN', 51.6780824, 4.7815545)),
            str_contains($url, 'Zilverschoon 20, 4921JN Made') => Http::response(streetAddress('Zilverschoon', 'Made', '20', '4921 JN', 51.6774583, 4.7817044)),
            default => Http::response(postcodeCentroid()),
        };
    });

    expect((new ZipCodeLocationLookup)->lookup('4921JN', 20))->toMatchArray([
        'street' => 'Zilverschoon',
        'city' => 'Made',
        'lat' => 51.6774583,
        'lng' => 4.7817044,
    ]);
});

it('rejects a Places candidate that carries no postal code', function () {
    // Regression: the guard used stripos($input, ''), which returns 0 rather
    // than false, so any candidate without a postal code was accepted.
    $placeWithoutPostalCode = ['status' => 'OK', 'result' => [
        'formatted_address' => 'Zilverschoon, Apeldoorn, Netherlands',
        'geometry' => ['location' => ['lat' => 52.2238632, 'lng' => 5.9864305]],
        'address_components' => [
            ['long_name' => 'Zilverschoon', 'short_name' => 'Zilverschoon', 'types' => ['route']],
            ['long_name' => 'Apeldoorn', 'short_name' => 'Apeldoorn', 'types' => ['locality', 'political']],
            ['long_name' => 'Netherlands', 'short_name' => 'NL', 'types' => ['country', 'political']],
        ],
    ]];

    Http::fake(function ($request) use ($placeWithoutPostalCode) {
        $url = urldecode($request->url());

        return match (true) {
            str_contains($url, 'postcode.tech') => Http::response('service unavailable', 503),
            str_contains($url, 'findplacefromtext') => Http::response(['status' => 'OK', 'candidates' => [['place_id' => 'apeldoorn-place']]]),
            str_contains($url, 'place/details') => Http::response($placeWithoutPostalCode),
            str_contains($url, 'latlng=') => Http::response(streetAddress('Zilverschoon', 'Made', '10', '4921 JN', 51.6780824, 4.7815545)),
            str_contains($url, 'Zilverschoon 20, 4921JN Made') => Http::response(streetAddress('Zilverschoon', 'Made', '20', '4921 JN', 51.6774583, 4.7817044)),
            default => Http::response(postcodeCentroid()),
        };
    });

    // The Apeldoorn candidate is discarded and the reverse-geocoding path wins.
    expect((new ZipCodeLocationLookup)->lookup('4921JN', 20))->toMatchArray([
        'city' => 'Made',
        'lat' => 51.6774583,
        'lng' => 4.7817044,
    ]);
});

it('reads address components whose type is not listed first', function () {
    Http::fake([
        'postcode.tech/*' => Http::response('service unavailable', 503),
        'maps.googleapis.com/*' => Http::response(streetAddress('Zilverschoon', 'Made', '20', '4921 JN', 51.6775, 4.7817)),
    ]);

    // `locality` arrives as ["political", "locality"] in streetAddress().
    expect((new ZipCodeLocationLookup)->lookup('4921JN', 20)['city'])->toBe('Made');
});

it('rejects an empty postal code', function () {
    expect(fn () => (new ZipCodeLocationLookup)->lookup('', 20))
        ->toThrow(InvalidArgumentException::class, 'Zip code cannot be empty');
});

it('requires Google Maps to be enabled', function () {
    expect(fn () => (new ZipCodeLocationLookup(false))->lookup('4921JN', 20))
        ->toThrow(InvalidArgumentException::class, 'Google Maps is required for address lookup');
});

it('caps every outgoing request with a timeout', function () {
    // Zonder timeout geldt Laravel's default van 30s per call, en het
    // herstelpad hierboven doet er tot vijf achter elkaar.
    $request = (new ReflectionMethod(ZipCodeLocationLookup::class, 'request'))
        ->invoke(new ZipCodeLocationLookup);

    expect($request->getOptions())
        ->toHaveKey('timeout', 5)
        ->toHaveKey('connect_timeout', 3);
});

it('logs a failing postcode.tech call before falling back to geocoding', function () {
    // De terugval was stil, waardoor een verlopen sleutel of een 429 (de limiet
    // is 60 per minuut) niet te onderscheiden was van een onbekend adres —
    // terwijl het geocoding-pad vaker geen of de verkeerde straat oplevert.
    // De spy zelf vasthouden in plaats van Log::spy() met
    // Log::shouldHaveReceived(): op oudere Laravel-versies geeft Facade::spy()
    // null terug, waardoor die helpers daar onbruikbaar zijn.
    Log::swap($logger = Mockery::spy(LoggerInterface::class));

    Http::fake([
        'postcode.tech/*' => Http::response('too many requests', 429),
        'maps.googleapis.com/*' => Http::response(streetAddress('Zilverschoon', 'Made', '20', '4921 JN', 51.6775, 4.7817)),
    ]);

    (new ZipCodeLocationLookup)->lookup('4921JN', 20);

    $logger->shouldHaveReceived('warning')
        ->once()
        ->withArgs(fn (string $message, array $context): bool => $message === 'Postcode.tech lookup failed, falling back to Google Maps'
            && $context['postcode'] === '4921JN'
            && $context['number'] === 20);
});

it('does not log a 404 from postcode.tech as a failure', function () {
    // Een onbekende combinatie is een verwachte uitkomst, geen storing.
    // De spy zelf vasthouden in plaats van Log::spy() met
    // Log::shouldHaveReceived(): op oudere Laravel-versies geeft Facade::spy()
    // null terug, waardoor die helpers daar onbruikbaar zijn.
    Log::swap($logger = Mockery::spy(LoggerInterface::class));

    Http::fake(['postcode.tech/*' => Http::response(['message' => 'No result for this combination.'], 404)]);

    expect(fn () => (new ZipCodeLocationLookup)->lookup('4921JN', 20))
        ->toThrow(AddressNotFoundException::class);

    $logger->shouldNotHaveReceived('warning');
});

it('explains which API key is missing instead of failing on a type error', function (string $key, string $expected) {
    config()->set($key, null);

    expect(fn () => new ZipCodeLocationLookup)
        ->toThrow(InvalidArgumentException::class, $expected);
})->with([
    ['services.postcode_tech.api_key', 'Postcode.tech API key must be configured in services config'],
    ['services.google.api_key', 'Google Maps API key must be configured in services config'],
]);
