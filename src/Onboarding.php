<?php
declare(strict_types=1);

interface SanctionsChecker
{
    public function hasHit(string $name, string $dob): bool;
}

interface AddressNormalizer
{
    public function normalize(string $address): string;
}

interface Repo
{
    public function findByNationalId(string $nationalId): ?array;

    public function create(array $data): int;
}

interface EventBus
{
    public function publish(string $topic, array $payload): void;
}

final class CustomerInput
{
    public function __construct(
        public readonly string $name,
        public readonly string $dob,
        public readonly string $nationalId,
        public readonly string $address,
    ) {}
}

final class CustomerOnboardingService
{
    public function __construct(
        private readonly SanctionsChecker $sanctionsChecker,
        private readonly AddressNormalizer $addressNormalizer,
        private readonly Repo $repo,
        private readonly EventBus $eventBus,
    ) {}

    /**
     * @return array{status: 'rejected'|'duplicate'|'created', customer_id?: int}
     */
    public function onboard(CustomerInput $customer): array
    {
        // 1) Compliance gate: sanctions
        if ($this->sanctionsChecker->hasHit($customer->name, $customer->dob)) {
            $this->eventBus->publish('onboarding_rejected', [
                'reason' => 'sanctions_hit',
                'national_id' => $customer->nationalId,
            ]);
            return ['status' => 'rejected'];
        }

        // 2) Deduplication
        $existing = $this->repo->findByNationalId($customer->nationalId);
        if ($existing !== null) {
            $this->eventBus->publish('onboarding_duplicate', [
                'national_id' => $customer->nationalId,
            ]);
            return ['status' => 'duplicate'];
        }

        // 3) Normalize address (best-effort)
        try {
            $normalizedAddress = $this->addressNormalizer->normalize($customer->address);
        } catch (\Throwable $e) {
            $normalizedAddress = $customer->address;
        }

        $savedId = $this->repo->create([
            'name' => $customer->name,
            'dob' => $customer->dob,
            'national_id' => $customer->nationalId,
            'address' => $normalizedAddress,
        ]);

        $this->eventBus->publish('onboarding_completed', ['customer_id' => $savedId]);

        return ['status' => 'created', 'customer_id' => $savedId];
    }
}