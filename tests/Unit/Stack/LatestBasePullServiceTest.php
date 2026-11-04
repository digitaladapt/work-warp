<?php

declare(strict_types=1);

namespace App\Tests\Unit\Stack;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The pull-enforcer service for the release command image.
 *
 * The host's deploy/compose.yaml is the only thing that decides which
 * images live on the host: compose pulls exactly the images its services
 * reference. The broker pins WW_IMAGE to the integration tag
 * (:develop-base), so the release tag (:latest-base) would never be
 * pulled — and the first release-promoted session would fail on a cold
 * host while a `docker pull` runs under it.
 *
 * The enforcer must reference the release tag, and it must boot and stop
 * successfully: ww-base deliberately has no default command (`CMD []` is
 * cleared — a bare `docker run <image>` fails loudly by design), so a
 * service that forgets `command:` errors instead of exiting quietly.
 * This test pins all four properties so the enforcer cannot silently
 * lose any of them to a well-meaning edit.
 *
 * @internal
 */
final class LatestBasePullServiceTest extends TestCase
{
    public function test_the_release_command_image_has_a_pull_enforcer_that_boots_and_stops_successfully(): void
    {
        $service = $this->enforcerService();

        self::assertSame(
            'digitaladapt/work-warp:latest-base',
            $service['image'],
            'The enforcer must reference the release tag: the broker already pins WW_IMAGE to the integration tag, so this service is the only path by which the release command image reaches the host.',
        );

        self::assertArrayHasKey(
            'command',
            $service,
            'ww-base has no default command by contract (CMD [] is cleared — a bare `docker run <image>` fails loudly), so an enforcer without `command:` does not exit 0; it errors.',
        );

        self::assertSame(
            'no',
            $service['restart'] ?? null,
            'The enforcer must not restart: its job ends when the container exits 0, and anything else turns a one-shot pull into a zombie loop.',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function enforcerService(): array
    {
        $services = $this->services();

        self::assertArrayHasKey(
            'latest-base-pull',
            $services,
            'deploy/compose.yaml has no latest-base-pull service: the release command image has no pull path to this host.',
        );

        return $services['latest-base-pull'];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function services(): array
    {
        static $services = null;

        if (null === $services) {
            $services = Yaml::parseFile(__DIR__.'/../../../deploy/compose.yaml')['services'];
        }

        return $services;
    }
}
