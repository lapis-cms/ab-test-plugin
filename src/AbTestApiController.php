<?php

declare(strict_types=1);

namespace Lapis\AbTest;

use InvalidArgumentException;
use Lapis\Http\EditorApi;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\Json;
use Tempest\Router\Get;
use Tempest\Router\Post;

use function explode;
use function is_array;
use function is_string;

/**
 * Editor API for managing A/B experiments (`/_lapis/api/ab-test*`).
 * Every endpoint requires a signed-in editor, and writes verify the `X-Lapis-Token` CSRF header.
 *
 * @internal
 */
final readonly class AbTestApiController
{
    /** Editor authentication/CSRF guard and the A/B test service. */
    public function __construct(
        private EditorApi $api,
        private AbTest $abTest,
    ) {}

    /** Lists all experiments with metrics and statistical significance. */
    #[Get('/_lapis/api/ab-test')]
    public function index(Request $request): Response
    {
        $denied = $this->api->deny($request);

        if (null !== $denied) {
            return $denied;
        }

        return new Json([
            'ok' => true,
            'experiments' => $this->abTest->results(),
        ]);
    }

    /** Creates a new running A/B experiment. */
    #[Post('/_lapis/api/ab-test/create')]
    public function create(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $slug = EditorApi::string($request, 'slug');
        $name = EditorApi::string($request, 'name');
        $variants = self::readVariants($request);

        try {
            $experiment = $this->abTest->create($slug, $name, $variants);
        } catch (InvalidArgumentException $exception) {
            return EditorApi::error($exception->getMessage());
        }

        return new Json([
            'ok' => true,
            'experiment' => $experiment,
            'experiments' => $this->abTest->results(),
        ]);
    }

    /** Updates an experiment's status (pause, resume, or complete with a winner). */
    #[Post('/_lapis/api/ab-test/status')]
    public function status(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $slug = EditorApi::string($request, 'slug');
        $status = EditorApi::string($request, 'status');
        $rawWinner = EditorApi::string($request, 'winner');
        $winner = '' === $rawWinner ? null : $rawWinner;

        try {
            $experiment = $this->abTest->setStatus($slug, $status, $winner);
        } catch (InvalidArgumentException $exception) {
            return EditorApi::error($exception->getMessage());
        }

        return new Json([
            'ok' => true,
            'experiment' => $experiment,
            'experiments' => $this->abTest->results(),
        ]);
    }

    /** Deletes an experiment and its statistics. */
    #[Post('/_lapis/api/ab-test/delete')]
    public function delete(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $slug = EditorApi::string($request, 'slug');

        if ('' === $slug) {
            return EditorApi::error('Experiment slug is required.');
        }

        $deleted = $this->abTest->delete($slug);

        return new Json([
            'ok' => true,
            'deleted' => $deleted,
            'experiments' => $this->abTest->results(),
        ]);
    }

    /**
     * Extracts variants from either a JSON list or a comma-separated string, defaulting to `['a', 'b']`.
     *
     * @return list<string>
     */
    private static function readVariants(Request $request): array
    {
        /** @var mixed $raw */
        $raw = EditorApi::input($request, 'variants');

        if (is_array($raw)) {
            $list = [];

            /** @var mixed $item */
            foreach ($raw as $item) {
                if (! is_string($item)) {
                    continue;
                }

                $list[] = $item;
            }

            return [] === $list ? ['a', 'b'] : $list;
        }

        if (is_string($raw) && '' !== $raw) {
            return explode(',', $raw);
        }

        return ['a', 'b'];
    }
}
