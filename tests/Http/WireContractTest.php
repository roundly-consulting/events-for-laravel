<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Events\Facades\Events;
use RoundlyConsulting\Events\Models\Event;
use RoundlyConsulting\Events\Tests\Fixtures\Models\User;
use RoundlyConsulting\Events\Tests\Support\Scenarios;
use RoundlyConsulting\PackageToolkit\Enums\KeyType;

/*
 * The wire contract the Rust twin (events-for-rust-laravel) replays: a scenario of JSON API calls
 * with their status and body, the event's calendar and its JSON-LD. The event's uuid reads
 * `<event>` and secret codes `<code>`, so random values don't reach the fixture. Run with
 * EVENTS_WRITE_CONTRACT=1 to rewrite it. Only the default key types on SQLite produce it.
 */

const EVENTS_WIRE_UUID = '<event>';

function eventsWireContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('EVENTS_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** Secret values replaced, the uuid made a placeholder. */
function eventsWireNormalise(mixed $value, string $uuid): mixed
{
    if (is_array($value)) {
        $out = [];

        foreach ($value as $key => $item) {
            $out[$key] = in_array($key, ['check_in_code'], true) && is_string($item) ? '<code>' : eventsWireNormalise($item, $uuid);
        }

        return $out;
    }

    return is_string($value) ? str_replace($uuid, EVENTS_WIRE_UUID, $value) : $value;
}

beforeEach(function (): void {
    $defaults = KeyType::fromConfig('events.key_type') === KeyType::BigInt
        && KeyType::fromConfig('events.primary_key_type') === KeyType::BigInt;

    if (Schema::getConnection()->getDriverName() !== 'sqlite' || ! $defaults) {
        $this->markTestSkipped('The contract fixtures come from SQLite with bigint keys.');
    }

    Scenarios::freeze();
});

afterEach(fn () => Scenarios::thaw());

it('matches the wire contract fixture', function (): void {
    $ada = User::factory()->create(['name' => 'Ada', 'email' => 'ada@example.com']);
    $bob = User::factory()->create(['name' => 'Bob', 'email' => 'bob@example.com']);
    $actors = ['ada' => $ada, 'bob' => $bob];

    $steps = [
        ['POST', '/api/events', 'ada', [
            'title' => ['en' => 'Jazz Night', 'sk' => 'Jazzový večer'],
            'description' => ['en' => 'A live quartet.'],
            'venue' => ['name' => 'Blue Note', 'city' => 'Bratislava', 'country' => 'sk', 'coordinates' => '48.1439,17.1097', 'timezone' => 'Europe/Bratislava'],
            'starts_at' => '2027-02-12 20:00',
            'duration' => 'PT3H',
            'capacity' => 120,
            'labels' => ['Live', 'Late night'],
            'tiers' => [['name' => 'Free entry', 'key' => 'free'], ['name' => 'Supporter', 'price' => '15', 'currency' => 'EUR', 'capacity' => 30]],
            'publish' => true,
        ]],
        ['POST', '/api/events', 'ada', ['title' => '', 'capacity' => -1, 'visibility' => 'secret']],
        ['POST', '/api/events', null, ['title' => 'Nope']],
        ['GET', '/api/events/<event>', null, null],
        ['GET', '/api/events/not-a-uuid', null, null],
        ['PUT', '/api/events/<event>/rsvp', 'bob', ['response' => 'going', 'tier' => 'free', 'guests' => 1]],
        ['PUT', '/api/events/<event>/rsvp', 'bob', ['response' => 'going', 'tier' => 'free', 'note' => 'Vegetarian']],
        ['GET', '/api/events/<event>', 'bob', null],
        ['POST', '/api/events/<event>/check-ins', 'ada', ['code' => '<code>']],
        ['POST', '/api/events/<event>/attendees/1/check-in', 'ada', []],
        ['POST', '/api/events/<event>/invitations', 'ada', ['person' => ['type' => 'user', 'id' => 2], 'message' => 'Come along']],
        ['GET', '/api/events/<event>/invitations', 'ada', null],
        ['GET', '/api/events/<event>/tiers', null, null],
        ['GET', '/api/events/<event>/attendees', 'ada', null],
        ['GET', '/api/events/<event>/attendees', 'bob', null],
        ['GET', '/api/events/<event>/hosts', null, null],
        ['GET', '/api/events?filter[when]=upcoming', null, null],
        ['GET', '/api/events?filter[nope]=1', null, null],
        ['GET', '/api/events?sort=distance', null, null],
        ['GET', '/api/event-venues', null, null],
        ['PATCH', '/api/event-venues/1', 'ada', ['capacity' => 200, 'shared' => true]],
        ['PATCH', '/api/event-venues/1', 'ada', ['capacity' => 200]],
        ['POST', '/api/events/<event>/cancel', 'bob', ['reason' => 'Mine now']],
        ['POST', '/api/events/<event>/tiers', 'ada', ['name' => 'Patron', 'key' => 'patron', 'price' => '40', 'currency' => 'EUR', 'capacity' => 5, 'max_party' => 2]],
        ['PATCH', '/api/events/<event>/tiers/patron', 'ada', ['price' => '-3']],
        ['POST', '/api/events/<event>/postpone', 'ada', ['reason' => 'Storm']],
        ['PUT', '/api/events/<event>/rsvp', 'bob', ['response' => 'interested']],
        ['DELETE', '/api/events/<event>/rsvp', 'bob', null],
        ['POST', '/api/events/<event>/reschedule', 'ada', ['starts_at' => '2027-03-05 19:30']],
        ['POST', '/api/events/<event>/hosts', 'ada', ['person' => ['type' => 'user', 'id' => 2]]],
        ['POST', '/api/events/<event>/hosts', 'ada', ['person' => ['type' => 'robot', 'id' => 2]]],
        ['GET', '/api/events/<event>/hosts', null, null],
        ['GET', '/api/events/<event>', 'ada', null],
    ];

    $uuid = null;
    $code = null;
    $calls = [];

    foreach ($steps as [$method, $uri, $actor, $body]) {
        if ($actor !== null) {
            $this->actingAs($actors[$actor]);
        } else {
            $this->app['auth']->forgetGuards();
        }

        $target = $uuid === null ? $uri : str_replace(EVENTS_WIRE_UUID, $uuid, $uri);
        $sent = $body;

        if (is_array($sent) && ($sent['code'] ?? null) === '<code>') {
            $sent['code'] = $code;
        }

        $response = $this->json($method, $target, $sent ?? []);

        if (is_string($response->json('data.check_in_code'))) {
            $code = $response->json('data.check_in_code');
        }

        if ($uuid === null && $method === 'POST' && $response->status() === 201) {
            $uuid = (string) $response->json('data.id');
        }

        $calls[] = [
            'method' => $method,
            'uri' => $uri,
            'actor' => $actor,
            'body' => $body,
            'status' => $response->status(),
            'response' => eventsWireNormalise($response->json(), (string) $uuid),
        ];
    }

    $this->app['auth']->forgetGuards();
    $calendar = $this->get('/api/events/'.$uuid.'/calendar.ics');
    $event = Event::query()->where('uuid', $uuid)->firstOrFail();

    eventsWireContract('api.json', json_encode(['calls' => $calls], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
    eventsWireContract('calendar.json', json_encode([
        'status' => $calendar->status(),
        'content_type' => $calendar->headers->get('Content-Type'),
        'content_disposition' => $calendar->headers->get('Content-Disposition'),
        'lines' => explode("\r\n", str_replace($uuid, EVENTS_WIRE_UUID, (string) $calendar->getContent())),
        'json_ld' => eventsWireNormalise(Events::jsonLd($event), $uuid),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");

    expect(DB::table('events')->count())->toBe(1);
});
