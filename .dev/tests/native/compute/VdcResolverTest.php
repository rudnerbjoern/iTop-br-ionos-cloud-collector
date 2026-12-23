<?php

/**
 * Verify VDC lookups against native iTop core/get replies.
 *
 * @copyright   Copyright (C) 2026 Björn Rudner
 * @license     https://www.gnu.org/licenses/gpl-3.0.en.html
 */

declare(strict_types=1);

namespace BR\IonosCloud\Collector\Tests\Unit\Compute;

use BR\IonosCloud\Collector\Tests\Support\RestResponse;
use BR\IonosCloud\Collector\VdcResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../../../collectors/src/VdcResolver.php';
require_once __DIR__.'/../../support/RestResponse.php';

/**
 * Verify VDC lookups against native iTop core/get replies.
 *
 * @since 0.3.0
 */
final class VdcResolverTest extends TestCase
{
    private const UUID = 'cbe1028b-907f-4254-bbc9-c05d70f02f80';
    private const CLOUD_FIELDS = ['provider_id' => '18', 'provider_resource_id' => self::UUID, 'org_id' => '27'];

    /**
     * Check request keys, tenant boundaries and reuse of a previously verified organization.
     *
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testResolvesReferencesWithScopedQueries(): void
    {
        $blockKey = "SELECT IPv6Block WHERE org_id = 27 AND firstip_text = '2001:0db8:abcd:1200:0000:0000:0000:0000'"
            ." AND lastip_text = '2001:0db8:abcd:12ff:ffff:ffff:ffff:ffff'";
        $expected = [
            ['Organization', 18, 'id,name', 2],
            ['Location', ['org_id' => 18, 'name' => 'de/fra/2'], 'name,org_id', 2],
            ['Organization', 27, 'id,name', 2],
            ['IPv6Block', $blockKey, 'org_id', 2],
            [
                'Cloud',
                ['provider_id' => 18, 'provider_resource_id' => self::UUID],
                'provider_id,provider_resource_id,org_id',
                2
            ],
        ];
        $responses = [
            RestResponse::One('Organization', 18),
            RestResponse::One('Location', 10, ['name' => 'de/fra/2', 'org_id' => '18']),
            RestResponse::One('Organization', 27),
            RestResponse::One('IPv6Block', 75, ['org_id' => '27']),
            RestResponse::One('Cloud', 82, self::CLOUD_FIELDS),
        ];
        $queries = [];
        $resolver = new VdcResolver(static function (...$args) use (&$queries, &$responses): array {
            $queries[] = $args;
            return array_shift($responses) ?? self::fail('Unexpected target request.');
        });

        self::assertSame(18, $resolver->Organization(18));
        self::assertSame(10, $resolver->Location(18, 'de/fra/2'));
        self::assertSame(75, $resolver->Ipv6Block(27, '2001:DB8:ABCD:1200::/56'));
        self::assertSame(82, $resolver->Cloud(18, 27, self::UUID));
        self::assertSame($expected, $queries);
    }

    /** @return iterable<string,array{string,list<int|string>}> Invalid lookup arguments. */
    public static function InvalidLookupArguments(): iterable
    {
        yield 'nonpositive organization' => ['organization', [0]];
        yield 'padded location' => ['location', [18, ' de/fra/2']];
        yield 'wrong prefix length' => ['ipv6Block', [27, '2001:db8::/64']];
        yield 'host bits set' => ['ipv6Block', [27, '2001:db8::1/56']];
        yield 'IPv4 address' => ['ipv6Block', [27, '127.0.0.1/56']];
        yield 'malformed suffix' => ['ipv6Block', [27, '2001:db8::/56/x']];
        yield 'empty prefix' => ['ipv6Block', [27, '']];
    }

    /**
     * @param list<int|string> $aArguments Lookup arguments rejected before transport.
     * @throws \PHPUnit\Framework\ExpectationFailedException If the result differs from the expected value.
     */
    #[DataProvider('invalidLookupArguments')]
    public function testRejectsMalformedInputBeforeSendingRequests(string $sMethod, array $aArguments): void
    {
        $calls = 0;
        $resolver = new VdcResolver(static function () use (&$calls): array {
            ++$calls;
            return [];
        });
        $this->expectException(RuntimeException::class);
        try {
            $resolver->$sMethod(...$aArguments);
        } finally {
            self::assertSame(0, $calls);
        }
    }

    /**
     * @return iterable<string,array{array<mixed>}> Unusable REST replies.
     */
    public static function InvalidOrganizationResponses(): iterable
    {
        $valid = RestResponse::One('Organization', 18);
        $ambiguous = $valid;
        $ambiguous['objects'] += RestResponse::One('Organization', 19)['objects'];
        $failedObject = $valid;
        $failedObject['objects']['Organization::18']['code'] = 100;
        $invalidKey = $valid;
        $invalidKey['objects']['Organization::18']['key'] = '18invalid';

        yield 'empty response' => [[]];
        yield 'null result set' => [['code' => 0, 'objects' => null]];
        yield 'REST error' => [['code' => 1, 'message' => 'private fixture']];
        yield 'multiple results' => [$ambiguous];
        yield 'object error' => [$failedObject];
        yield 'invalid key' => [$invalidKey];
        yield 'wrong class' => [RestResponse::One('Location', 18)];
        yield 'wrong ID' => [RestResponse::One('Organization', 19)];
    }

    /**
     * @param array<string,mixed> $aResponse An unsuccessful or inconsistent iTop reply.
     * @throws \PHPUnit\Framework\AssertionFailedError If a required contract is violated.
     */
    #[DataProvider('invalidOrganizationResponses')]
    public function testRejectsUnusableOrganizationResponses(array $aResponse): void
    {
        $resolver = new VdcResolver(static fn () => $aResponse);
        try {
            $resolver->Organization(18);
        } catch (RuntimeException $error) {
            self::assertStringNotContainsString('private fixture', $error->getMessage());
            return;
        }
        self::fail('Resolver accepted an invalid organization response.');
    }

    /**
     * Transport exceptions can contain sensitive HTTP content.
     *
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testTransportFailureHidesResponseDetails(): void
    {
        $resolver = new VdcResolver(static fn () => throw new RuntimeException('private fixture'));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/^iTop core\/get failed for Organization\.$/D');
        $resolver->Organization(18);
    }

    /** @return iterable<string,array{string,int}> Mismatches in returned provider locations. */
    public static function MismatchedLocations(): iterable
    {
        yield 'case differs' => ['DE/FRA/2', 18];
        yield 'different provider' => ['de/fra/2', 19];
    }

    /**
     * The location must belong to the provider and match the exact IONOS code.
     *
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[DataProvider('mismatchedLocations')]
    public function testRejectsMismatchedLocation(string $sName, int $iOwner): void
    {
        $resolver = new VdcResolver(static fn ($class) => $class === 'Organization'
            ? RestResponse::One($class, 18) : RestResponse::One($class, 10, ['name' => $sName, 'org_id' => $iOwner]));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('differs from the requested provider or code');
        $resolver->Location(18, 'de/fra/2');
    }

    /**
     * A matching prefix in another tenant cannot be associated with the VDC.
     *
     * @throws \RuntimeException If the fixture is invalid.
     */
    public function testRejectsBlockOwnedByAnotherTenant(): void
    {
        $resolver = new VdcResolver(static fn ($class) => $class === 'Organization'
            ? RestResponse::One($class, 27) : RestResponse::One($class, 75, ['org_id' => 18]));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('belongs to a different tenant');
        $resolver->Ipv6Block(27, '2001:db8::/56');
    }

    /** @return iterable<string,array{string,int|string}> Returned properties inconsistent with the expected VDC. */
    public static function MismatchedCloudFields(): iterable
    {
        yield 'wrong provider' => ['provider_id', 19];
        yield 'wrong customer' => ['org_id', 28];
        yield 'wrong resource' => ['provider_resource_id', 'another-resource'];
    }

    /**
     * The owning tenant, provider and cloud resource identity must all match.
     *
     * @throws \RuntimeException If the fixture is invalid.
     */
    #[DataProvider('mismatchedCloudFields')]
    public function testRejectsMismatchedCloud(string $sField, int|string $value): void
    {
        $resolver = new VdcResolver(
            static fn () => RestResponse::One('Cloud', 82, [$sField => $value] + self::CLOUD_FIELDS)
        );
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('differs from the expected VDC or its owner');
        $resolver->Cloud(18, 27, self::UUID);
    }
}
