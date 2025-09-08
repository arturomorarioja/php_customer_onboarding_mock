<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once 'src/Onboarding.php';

final class OnboardingTest extends TestCase
{
    private function makeCustomer(): CustomerInput
    {
        return new CustomerInput(
            name: 'Simone L. Laursen',
            dob: '1968-12-15',
            nationalId: '1512680824',
            address: 'Pilekrogen 49, 1451 København K',
        );
    }

    //
    // Positive tests
    //

    #[Group('positive')]
    public function testNormalizesAddressAndCreates(): void
    {
        // Arrange
        $c = $this->makeCustomer();

        $sanctions = $this->createMock(SanctionsChecker::class);
        $sanctions->method('hasHit')->willReturn(false);

        $normalizer = $this->createMock(AddressNormalizer::class);
        $normalizer->expects($this->once())
            ->method('normalize')
            ->with($c->address)
            ->willReturn('Pilekrogen 49, 1451 København K (N)');

        $capturedPayload = null;
        $repo = $this->createMock(Repo::class);
        $repo->method('findByNationalId')->willReturn(null);
        $repo->method('create')->willReturnCallback(function (array $payload) use (&$capturedPayload) {
            $capturedPayload = $payload;
            return 42;
        });

        $events = $this->createMock(EventBus::class);
        $events->expects($this->once())
            ->method('publish')
            ->with('onboarding_completed', ['customer_id' => 42]);

        // Arrange/Act
        $svc = new CustomerOnboardingService($sanctions, $normalizer, $repo, $events);
        $out = $svc->onboard($c);

        // Assert
        $this->assertSame(['status' => 'created', 'customer_id' => 42], $out);
        $this->assertSame([
            'name' => $c->name,
            'dob' => $c->dob,
            'national_id' => $c->nationalId,
            'address' => 'Pilekrogen 49, 1451 København K (N)',
        ], $capturedPayload);
    }

    #[Group('positive')]
    public function testFallsBackWhenNormalizerFails(): void
    {
        // Arrange
        $c = $this->makeCustomer();

        $sanctions = $this->createMock(SanctionsChecker::class);
        $sanctions->method('hasHit')->willReturn(false);

        $normalizer = $this->createMock(AddressNormalizer::class);
        $normalizer->expects($this->once())
            ->method('normalize')
            ->with($c->address)
            ->willThrowException(new \RuntimeException('API down'));

        $capturedPayload = null;
        $repo = $this->createMock(Repo::class);
        $repo->method('findByNationalId')->willReturn(null);
        $repo->method('create')->willReturnCallback(function (array $payload) use (&$capturedPayload) {
            $capturedPayload = $payload;
            return 99;
        });

        $events = $this->createMock(EventBus::class);
        $events->expects($this->once())
            ->method('publish')
            ->with('onboarding_completed', ['customer_id' => 99]);

        // Arrange/Act
        $svc = new CustomerOnboardingService($sanctions, $normalizer, $repo, $events);
        $out = $svc->onboard($c);

        // Assert
        $this->assertSame('created', $out['status']);
        $this->assertSame($c->address, $capturedPayload['address']);
    }

    //
    // Negative tests 
    //

    #[Group('negative')]
    public function testRejectsOnSanctionsHit(): void
    {
        // Arrange
        $c = $this->makeCustomer();

        $sanctions = $this->createMock(SanctionsChecker::class);
        $sanctions->method('hasHit')->willReturn(true);

        $normalizer = $this->createMock(AddressNormalizer::class);

        $repo = $this->createMock(Repo::class);

        $events = $this->createMock(EventBus::class);
        $events->expects($this->once())
            ->method('publish')
            ->with('onboarding_rejected', [
                'reason' => 'sanctions_hit',
                'national_id' => '1512680824',
            ]);

        // Arrange/Act
        $svc = new CustomerOnboardingService($sanctions, $normalizer, $repo, $events);
        $out = $svc->onboard($c);

        // Assert
        $this->assertSame(['status' => 'rejected'], $out);
        $repo->expects($this->never())->method('findByNationalId');
        $repo->expects($this->never())->method('create');
        $normalizer->expects($this->never())->method('normalize');
    }

    #[Group('negative')]
    public function testDetectsDuplicateAndSkipsCreation(): void
    {
        // Arrange
        $c = $this->makeCustomer();

        $sanctions = $this->createMock(SanctionsChecker::class);
        $sanctions->method('hasHit')->willReturn(false);

        $normalizer = $this->createMock(AddressNormalizer::class);

        $repo = $this->createMock(Repo::class);
        $repo->method('findByNationalId')->willReturn(['id' => 7, 'national_id' => '1512680824']);

        $events = $this->createMock(EventBus::class);
        $events->expects($this->once())
            ->method('publish')
            ->with('onboarding_duplicate', ['national_id' => '1512680824']);

        // Arrange/Act
        $svc = new CustomerOnboardingService($sanctions, $normalizer, $repo, $events);
        $out = $svc->onboard($c);

        // Assert
        $this->assertSame(['status' => 'duplicate'], $out);
        $repo->expects($this->never())->method('create');
        $normalizer->expects($this->never())->method('normalize');
    }
}