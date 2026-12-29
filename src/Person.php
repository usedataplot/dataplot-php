<?php

declare(strict_types=1);

namespace DataPlot;

/** One person, for as long as you need them: usually one request. */
final class Person
{
    private ?string $userId;

    private ?string $anonymousId;

    private ?string $groupId = null;

    /**
     * Use `person` instead.
     *
     * @internal
     *
     * @param \Closure(string, array<string, string|null>, array<mixed>|null, array<string, string|null>): void $emit
     */
    public function __construct(
        private readonly \Closure $emit,
        ?string $userId,
        ?string $anonymousId,
        private readonly ?string $ip,
        private readonly ?string $userAgent,
    ) {
        $this->userId = Event::isId($userId) ? $userId : null;
        $this->anonymousId = Event::isId($anonymousId) ? $anonymousId : null;
        if ($this->userId === null && $this->anonymousId === null) {
            $this->anonymousId = Event::uuid();
        }
    }

    /**
     * Records that they did something. Give it an ID, or a name and description for your team too:
     *
     *     $person->track('invoice_paid', ['amount' => 49]);
     *     $person->track(name: 'Invoice paid', description: 'The bank confirmed it');
     *
     * @param array<mixed>|null $properties
     */
    public function track(
        ?string $event = null,
        ?array $properties = null,
        ?string $name = null,
        ?string $description = null,
    ): void {
        $name = Event::text($name, Event::NAME_LENGTH);
        $this->emit($event ?? Event::toId($name ?? ''), $properties, [
            'event_name' => $name,
            'event_description' => Event::text($description, Event::DESCRIPTION_LENGTH),
        ]);
    }

    /**
     * Says who they are. What they did with this anonymous ID becomes theirs.
     *
     * @param array<mixed>|null $traits
     */
    public function identify(string $userId, ?array $traits = null): void
    {
        if (!Event::isId($userId)) {
            return;
        }
        // An anonymous ID belongs to one person.
        if ($this->userId !== null && $this->userId !== $userId) {
            $this->reset();
        }
        $this->userId = $userId;
        $this->emit('$identify', $traits);
    }

    /**
     * Puts them in a group, such as a company. Later events of this person carry it.
     *
     * @param array<mixed> $traits
     */
    public function group(string $groupId, array $traits = []): void
    {
        if (!Event::isId($groupId)) {
            return;
        }
        $this->groupId = $groupId;
        $this->emit('$group', ['group_id' => $groupId] + $traits);
    }

    /** Forgets them and starts a new anonymous ID. */
    public function reset(): void
    {
        $this->userId = null;
        $this->anonymousId = Event::uuid();
        $this->groupId = null;
    }

    /**
     * @param array<mixed>|null $properties
     * @param array<string, string|null> $details
     */
    private function emit(string $event, ?array $properties, array $details = []): void
    {
        ($this->emit)($event, [
            'user_id' => $this->userId,
            'anonymous_id' => $this->anonymousId,
            'ip' => $this->ip,
            'user_agent' => $this->userAgent,
        ], $properties, ['group_id' => $this->groupId, ...$details]);
    }
}
