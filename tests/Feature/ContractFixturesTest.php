<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Events\Actions\Internal\ResolveScheduleAction;
use RoundlyConsulting\Events\DataTransferObjects\ScheduleData;
use RoundlyConsulting\Events\Exceptions\EventsException;
use RoundlyConsulting\Events\Models\Event;
use RoundlyConsulting\Events\Support\Durations;
use RoundlyConsulting\Events\Support\EventInput;
use RoundlyConsulting\Events\Support\InvitationTokens;
use RoundlyConsulting\Events\Support\RandomCheckInCodes;
use RoundlyConsulting\Events\Support\ReminderSchedule;
use RoundlyConsulting\Events\Support\Text;
use RoundlyConsulting\Events\Support\TierInput;
use RoundlyConsulting\PackageToolkit\Enums\KeyType;

/*
 * The contract fixtures the Rust twin (events-for-rust-laravel) copies byte-identical: the seven
 * tables' SQLite schema, schedule resolution over edge inputs (wall clock, offsets, DST gap and
 * overlap, all-day ranges, durations, doors), reminder due times, and the code / token / input
 * normalisers. Run with EVENTS_WRITE_CONTRACT=1 to rewrite them. Only the default key types on
 * SQLite produce them.
 */

function eventsContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('EVENTS_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function eventsContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
}

/**
 * The outcome of a normaliser: its value, or the error code and message it throws.
 *
 * @return array{value: mixed}|array{error: string, message: string}
 */
function eventsOutcome(Closure $run): array
{
    try {
        return ['value' => $run()];
    } catch (EventsException $exception) {
        return ['error' => $exception->errorCode(), 'message' => $exception->getMessage()];
    }
}

function eventsIso(?DateTimeInterface $instant): ?string
{
    return $instant === null ? null : $instant->format('Y-m-d\TH:i:s\Z');
}

beforeEach(function (): void {
    $defaults = KeyType::fromConfig('events.key_type') === KeyType::BigInt
        && KeyType::fromConfig('events.primary_key_type') === KeyType::BigInt;

    if (Schema::getConnection()->getDriverName() !== 'sqlite' || ! $defaults) {
        $this->markTestSkipped('The contract fixtures come from SQLite with bigint keys.');
    }
});

it('matches the schema contract fixture', function (): void {
    $tables = [];

    foreach (['event_venues', 'events', 'event_admission_tiers', 'event_rsvps', 'event_hosts', 'event_invitations', 'event_reminder_deliveries'] as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $foreignKeys = array_map(static fn (array $key): array => [
            'columns' => $key['columns'],
            'foreign_table' => $key['foreign_table'],
            'foreign_columns' => $key['foreign_columns'],
            'on_update' => strtolower((string) $key['on_update']),
            'on_delete' => strtolower((string) $key['on_delete']),
        ], Schema::getForeignKeys($table));
        // Sorted by their columns, as the Rust schema dump sorts them.
        usort($foreignKeys, static fn (array $a, array $b): int => strcmp(implode(',', $a['columns']), implode(',', $b['columns'])));

        $tables[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }

    eventsContract('schema.sqlite.json', eventsContractJson($tables));
});

it('matches the schedule contract fixture', function (): void {
    $cases = [
        ['label' => 'naked wall clock', 'timezone' => 'Europe/Bratislava', 'starts_at' => '2026-07-01 19:00'],
        ['label' => 'with seconds', 'timezone' => 'Europe/Bratislava', 'starts_at' => '2026-07-01 19:00:30', 'ends_at' => '2026-07-01 22:15:00'],
        ['label' => 't separator', 'timezone' => 'America/New_York', 'starts_at' => '2026-07-01T19:00', 'ends_at' => '2026-07-01T21:30:00'],
        ['label' => 'utc offset z', 'timezone' => 'Europe/Bratislava', 'starts_at' => '2026-07-01T17:00:00Z', 'ends_at' => '2026-07-01T19:00:00Z'],
        ['label' => 'explicit offset', 'timezone' => 'Asia/Tokyo', 'starts_at' => '2026-07-01T10:00:00+02:00', 'ends_at' => '2026-07-01T12:00:00-04:00'],
        ['label' => 'date only', 'timezone' => 'Europe/Bratislava', 'starts_at' => '2026-07-01'],
        ['label' => 'dst gap refused', 'timezone' => 'Europe/Bratislava', 'starts_at' => '2026-03-29 02:30'],
        ['label' => 'dst gap us', 'timezone' => 'America/New_York', 'starts_at' => '2026-03-08 02:00'],
        ['label' => 'dst overlap earlier', 'timezone' => 'Europe/Bratislava', 'starts_at' => '2026-10-25 02:30', 'duration' => 'PT1H'],
        ['label' => 'dst overlap us', 'timezone' => 'America/New_York', 'starts_at' => '2026-11-01 01:15', 'ends_at' => '2026-11-01 03:00'],
        ['label' => 'half hour fall back', 'timezone' => 'Australia/Lord_Howe', 'starts_at' => '2026-04-05 01:45', 'duration' => 'PT2H'],
        ['label' => 'default duration', 'timezone' => 'UTC', 'starts_at' => '2026-07-01 10:00'],
        ['label' => 'iso duration', 'timezone' => 'UTC', 'starts_at' => '2026-07-01 10:00', 'duration' => 'PT3H30M'],
        ['label' => 'iso days', 'timezone' => 'Europe/Bratislava', 'starts_at' => '2026-03-28 12:00', 'duration' => 'P2D'],
        ['label' => 'iso week', 'timezone' => 'UTC', 'starts_at' => '2026-07-01 10:00', 'duration' => 'P1W'],
        ['label' => 'lenient hours', 'timezone' => 'UTC', 'starts_at' => '2026-07-01 10:00', 'duration' => '3 hours'],
        ['label' => 'lenient minutes', 'timezone' => 'UTC', 'starts_at' => '2026-07-01 10:00', 'duration' => '90 minutes'],
        ['label' => 'lenient mixed', 'timezone' => 'UTC', 'starts_at' => '2026-07-01 10:00', 'duration' => '1 day 2 hours'],
        ['label' => 'zero duration', 'timezone' => 'UTC', 'starts_at' => '2026-07-01 10:00', 'duration' => 'PT0S'],
        ['label' => 'nonsense duration', 'timezone' => 'UTC', 'starts_at' => '2026-07-01 10:00', 'duration' => 'nonsense'],
        ['label' => 'end before start', 'timezone' => 'UTC', 'starts_at' => '2026-07-01 10:00', 'ends_at' => '2026-07-01 09:00'],
        ['label' => 'end equals start', 'timezone' => 'UTC', 'starts_at' => '2026-07-01 10:00', 'ends_at' => '2026-07-01 10:00'],
        ['label' => 'thirty one days', 'timezone' => 'UTC', 'starts_at' => '2026-07-01 10:00', 'ends_at' => '2026-08-01 10:00'],
        ['label' => 'too long', 'timezone' => 'UTC', 'starts_at' => '2026-07-01 10:00', 'ends_at' => '2026-08-01 10:00:01'],
        ['label' => 'max across dst local', 'timezone' => 'Europe/Bratislava', 'starts_at' => '2026-03-20 10:00', 'ends_at' => '2026-04-20 10:00'],
        ['label' => 'max across dst elapsed', 'timezone' => 'Europe/Bratislava', 'starts_at' => '2026-10-20 10:00', 'ends_at' => '2026-11-20 10:00'],
        ['label' => 'max across dst elapsed over', 'timezone' => 'Europe/Bratislava', 'starts_at' => '2026-10-20 10:00', 'ends_at' => '2026-11-20 10:00:01'],
        ['label' => 'doors ok', 'timezone' => 'UTC', 'starts_at' => '2026-07-01 20:00', 'doors_open_at' => '2026-07-01 19:00'],
        ['label' => 'doors at start', 'timezone' => 'UTC', 'starts_at' => '2026-07-01 20:00', 'doors_open_at' => '2026-07-01 20:00'],
        ['label' => 'doors twelve hours', 'timezone' => 'UTC', 'starts_at' => '2026-07-01 20:00', 'doors_open_at' => '2026-07-01 08:00'],
        ['label' => 'doors too early', 'timezone' => 'UTC', 'starts_at' => '2026-07-01 20:00', 'doors_open_at' => '2026-07-01 07:59'],
        ['label' => 'doors after start', 'timezone' => 'UTC', 'starts_at' => '2026-07-01 20:00', 'doors_open_at' => '2026-07-01 20:01'],
        ['label' => 'no start', 'timezone' => 'UTC'],
        ['label' => 'bad timezone', 'timezone' => 'Mars/Olympus', 'starts_at' => '2026-07-01 10:00'],
        ['label' => 'empty start', 'timezone' => 'UTC', 'starts_at' => '   '],
        ['label' => 'garbage start', 'timezone' => 'UTC', 'starts_at' => 'not a date'],
        ['label' => 'impossible date', 'timezone' => 'UTC', 'starts_at' => '2026-02-30 10:00'],
        ['label' => 'all day single', 'timezone' => 'Europe/Bratislava', 'all_day_from' => '2026-07-01'],
        ['label' => 'all day range', 'timezone' => 'America/New_York', 'all_day_from' => '2026-07-01', 'all_day_through' => '2026-07-03'],
        ['label' => 'all day over dst', 'timezone' => 'Europe/Bratislava', 'all_day_from' => '2026-03-28', 'all_day_through' => '2026-03-29'],
        ['label' => 'all day reversed', 'timezone' => 'UTC', 'all_day_from' => '2026-07-03', 'all_day_through' => '2026-07-01'],
        ['label' => 'all day bad date', 'timezone' => 'UTC', 'all_day_from' => '2026-13-01'],
        ['label' => 'all day loose date', 'timezone' => 'UTC', 'all_day_from' => '2026-7-1'],
        ['label' => 'all day doors', 'timezone' => 'UTC', 'all_day_from' => '2026-07-01', 'doors_open_at' => '2026-07-01 08:00'],
        ['label' => 'all day too long', 'timezone' => 'UTC', 'all_day_from' => '2026-07-01', 'all_day_through' => '2026-07-31'],
        ['label' => 'all day longest', 'timezone' => 'UTC', 'all_day_from' => '2026-07-01', 'all_day_through' => '2026-07-30'],
    ];

    $rows = [];

    foreach ($cases as $case) {
        $input = new ScheduleData(
            startsAt: $case['starts_at'] ?? null,
            endsAt: $case['ends_at'] ?? null,
            duration: $case['duration'] ?? null,
            allDayFrom: $case['all_day_from'] ?? null,
            allDayThrough: $case['all_day_through'] ?? null,
            doorsOpenAt: $case['doors_open_at'] ?? null,
        );

        $rows[] = ['input' => $case, 'result' => eventsOutcome(static function () use ($input, $case): array {
            $resolved = app(ResolveScheduleAction::class)->execute($input, $case['timezone']);

            return [
                'timezone' => $resolved->timezone,
                'starts_at' => eventsIso($resolved->startsAt),
                'ends_at' => eventsIso($resolved->endsAt),
                'all_day' => $resolved->allDay,
                'doors_open_at' => eventsIso($resolved->doorsOpenAt),
            ];
        })];
    }

    $durations = ['PT2H', 'PT3H30M', 'P1D', 'P1W', 'P1DT2H', 'PT90M', 'PT0S', 'P', 'PT', 'P1Y', 'P1M', 'PT1.5H', 'pt2h', '2 hours', '-PT1H', ''];

    eventsContract('schedule.json', eventsContractJson([
        'cases' => $rows,
        'iso_durations' => array_map(static fn (string $value): array => [
            'input' => $value,
            'valid' => Durations::iso($value) !== null,
        ], $durations),
    ]));
});

it('matches the reminders contract fixture', function (): void {
    config()->set('events.reminders.all_day_at', '09:00');

    $events = [
        'timed' => ['timezone' => 'Europe/Bratislava', 'starts_at' => '2026-07-10 17:00:00', 'all_day' => false, 'starts_on' => '2026-07-10'],
        'after spring dst' => ['timezone' => 'Europe/Bratislava', 'starts_at' => '2026-03-29 17:00:00', 'all_day' => false, 'starts_on' => '2026-03-29'],
        'after fall dst' => ['timezone' => 'America/New_York', 'starts_at' => '2026-11-01 23:00:00', 'all_day' => false, 'starts_on' => '2026-11-01'],
        'all day' => ['timezone' => 'Europe/Bratislava', 'starts_at' => '2026-07-09 22:00:00', 'all_day' => true, 'starts_on' => '2026-07-10'],
        'all day new york' => ['timezone' => 'America/New_York', 'starts_at' => '2026-07-10 04:00:00', 'all_day' => true, 'starts_on' => '2026-07-10'],
    ];

    $offsets = ['PT1H', 'PT15M', 'P1D', 'P1DT2H', 'P2D', 'P1W', 'PT24H', 'nonsense'];

    $rows = [];

    foreach ($events as $label => $attributes) {
        $event = (new Event)->forceFill($attributes);
        $due = [];

        foreach ($offsets as $offset) {
            $due[$offset] = eventsIso(ReminderSchedule::dueAt($event, $offset));
        }

        $rows[] = ['event' => $label, 'input' => $attributes, 'anchor' => eventsIso(ReminderSchedule::anchor($event)), 'due' => $due];
    }

    eventsContract('reminders.json', eventsContractJson(['all_day_at' => '09:00', 'events' => $rows]));
});

it('matches the codes contract fixture', function (): void {
    $codes = app(RandomCheckInCodes::class);
    $tokens = app(InvitationTokens::class);
    $code = 'EV1-ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    $scans = [
        $code, '  '.strtolower($code).'  ', 'https://example.com/check-in?c='.$code, $code.'XYZ', 'EV1-ABC', 'EV2-ABCDEFGHIJKLMNOPQRSTUVWXYZ234567',
        'EV1-ABCDEFGHIJKLMNOPQRSTUVWXYZ23456', 'EV1-ABCDEFGHIJKLMNOPQRSTUVWXYZ234561', '', "\t".$code."\n",
    ];

    $tokenInputs = ['INV1-ABCDEFGHIJKLMNOPQRSTUVWXYZ234567', ' inv1-abcdefghijklmnopqrstuvwxyz234567 ', 'INV1-ABCDEFGHIJKLMNOPQRSTUVWXYZ23456', 'INV1-ABCDEFGHIJKLMNOPQRSTUVWXYZ2345678', 'nope', ''];

    $names = [['en' => 'General admission'], ['en' => 'VIP & Friends', 'sk' => 'VIP'], ['sk' => 'Študent'], ['en' => '  Early   Bird  '], ['en' => '!!!'], ['en' => str_repeat('long ', 20)], ['en' => 'Žltý lístok']];
    $prices = ['25', '25.50', ' 9.99 ', '0', '0.00', '-1', 'abc', '1.234', '1000000'];
    $lines = ['Plain', '  padded  ', "tab\tand\nnew line", "nul\u{0000}byte", "bell\u{0007}x", "del\u{007F}x", "\r\n"];
    $urls = ['https://meet.example.com/abc', ' http://example.com ', 'ftp://example.com', 'javascript:alert(1)', 'https://', 'example.com', '', 'https://exa mple.com', 'https://example.com/'.str_repeat('a', 2040)];
    $reminders = [['PT1H', 'P1D'], ['PT1H', 'PT1H'], ['PT4M'], ['PT5M'], ['P31D'], ['P32D'], ['1 hour'], ['PT1H', 'PT2H', 'PT3H', 'PT4H', 'PT5H', 'PT6H'], []];

    eventsContract('codes.json', eventsContractJson([
        'check_in' => [
            'hash' => ['code' => $code, 'sha256' => $codes->hash($code)],
            'extract' => array_map(static fn (string $input): array => ['input' => $input, 'code' => $codes->extract($input)], $scans),
        ],
        'invitation_tokens' => array_map(static fn (string $input): array => ['input' => $input, 'hash' => $tokens->hash($input)], $tokenInputs),
        'tier_keys' => array_map(static fn (array $name): array => ['name' => $name, 'key' => eventsOutcome(static fn (): string => TierInput::key(null, TierInput::name($name)))], $names),
        'prices' => array_map(static fn (string $price): array => ['input' => $price, 'price' => eventsOutcome(static function () use ($price): ?array {
            $money = TierInput::price($price);

            return $money === null ? null : $money->toArray();
        })], $prices),
        'text' => array_map(static fn (string $line): array => ['input' => $line, 'line' => Text::line($line), 'block' => Text::block($line)], $lines),
        'online_urls' => array_map(static fn (string $url): array => ['input' => $url, 'url' => eventsOutcome(static fn (): ?string => EventInput::onlineUrl($url))], $urls),
        'reminders' => array_map(static fn (array $offsets): array => ['input' => $offsets, 'offsets' => eventsOutcome(static fn (): ?array => EventInput::reminders($offsets))], $reminders),
    ]));
});
