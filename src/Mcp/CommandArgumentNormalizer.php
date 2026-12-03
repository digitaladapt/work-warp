<?php

declare(strict_types=1);

namespace App\Mcp;

use JsonException;
use Mcp\Event\RequestEvent as McpRequestEvent;
use Mcp\Schema\Request\CallToolRequest;
use Override;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Accepts a JSON-encoded `cmd` string at the MCP boundary, without accepting
 * shell strings.
 *
 * The schema, the tool description and the HTTP endpoint all say `cmd` is an
 * argv array, and they stay that way. Some clients nevertheless send the
 * array as a *stringified* JSON value — `{"cmd": "[\"ls\"]"}` rather than
 * `{"cmd": ["ls"]}` — and the SDK's schema validation refuses that before the
 * tool can see it. That input is one decode away from the shape the schema
 * describes, so this shim does that one decode before validation, and only
 * for the two command tools.
 *
 * This is deliberately not a second argument form in the schema. A plain
 * string (`"ls -la"`) still fails validation and is never re-parsed: the
 * design rule is that `cmd` is an argv vector and nothing here hands a command
 * line to a shell. A JSON object, a scalar, or malformed JSON is also left
 * untouched, so the schema remains the authority on what is acceptable.
 *
 * The SDK dispatches this event after parsing the request and before
 * `CallToolHandler` validates its arguments, which is the only point where a
 * repair can happen without duplicating the dispatch path. It is the
 * handshake-era path, the one the published 2025-03-26 transport (and
 * resident) uses. See `docs/design/DOCKER-ACCESS.md` §5a for why the wire
 * shape stays an array.
 */
final class CommandArgumentNormalizer implements EventSubscriberInterface
{
    /**
     * The tools whose `cmd` is an argv vector. Named explicitly rather than
     * inferred from a schema property: a future tool that calls something
     * `cmd` should opt in here, not inherit a repair by accident.
     *
     * @var list<string>
     */
    private const array COMMAND_TOOLS = ['quick_command', 'run_command'];

    /**
     * @return array<string, string>
     */
    #[Override]
    public static function getSubscribedEvents(): array
    {
        return [McpRequestEvent::class => 'onRequest'];
    }

    public function onRequest(McpRequestEvent $event): void
    {
        $request = $event->getRequest();

        if (!$request instanceof CallToolRequest || !\in_array($request->name, self::COMMAND_TOOLS, true)) {
            return;
        }

        $cmd = $request->arguments['cmd'] ?? null;

        if (!\is_string($cmd)) {
            return;
        }

        try {
            $decoded = json_decode($cmd, false, 512, \JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return;
        }

        // Only a JSON array is the argv shape the schema asks for. With
        // associative decoding off, an object is an stdClass and a scalar is a
        // scalar, so this check is exactly "the string contained a JSON array".
        if (!\is_array($decoded)) {
            return;
        }

        $arguments = $request->arguments;
        $arguments['cmd'] = $decoded;

        // Rebuilding the request is how `arguments` is replaced: the request
        // object is immutable apart from the id/meta decorators. Carry both
        // so the response still belongs to the caller's request.
        $normalized = (new CallToolRequest($request->name, $arguments))
            ->withId($request->getId());

        if (null !== $meta = $request->getMeta()) {
            $normalized = $normalized->withMeta($meta);
        }

        $event->setRequest($normalized);
    }
}
