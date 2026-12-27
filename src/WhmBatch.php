<?php

declare(strict_types=1);

namespace Itxshakil\CpanelWhm;

use InvalidArgumentException;
use Itxshakil\CpanelWhm\Contracts\WhmClient;
use Itxshakil\CpanelWhm\Data\Upload;
use Itxshakil\CpanelWhm\Events\WhmFunctionSucceeded;
use Itxshakil\CpanelWhm\Exceptions\WhmException;
use Itxshakil\CpanelWhm\Support\Changes;
use Itxshakil\CpanelWhm\Support\Params;
use SensitiveParameter;

/**
 * Several WHM API 1 functions in one request, through WHM's batch function.
 *
 *     $results = Whm::batch()
 *         ->add('accountsummary', ['user' => 'acme'])
 *         ->add('showbw', ['searchtype' => 'user', 'search' => 'acme'])
 *         ->send();
 *
 *     $results[0]->get('acct.0.domain');
 *     $results->throw();   // the first failed command, if any
 *
 * The batch is one call that changes things as far as retries go: it is never
 * retried or cached, whatever its commands are.
 */
final class WhmBatch
{
    /**
     * @var list<array{function: string, params: array<string, mixed>}>
     */
    private array $commands = [];

    private bool $abortOnError = false;

    private ?int $timeout = null;

    public function __construct(private readonly WhmClient $client) {}

    /**
     * @param  array<string, mixed>  $params  normalised like Whm::call(): nulls left out, booleans as 1/0, lists repeated
     */
    public function add(string $function, #[SensitiveParameter] array $params = []): self
    {
        $params = Params::normalise($params);

        foreach ($params as $key => $value) {
            if ($value instanceof Upload) {
                throw new InvalidArgumentException("Parameter [{$key}] is a file, and a batch can't carry one. Call the function on its own.");
            }
        }

        $this->commands[] = ['function' => $function, 'params' => $params];

        return $this;
    }

    /**
     * Stop at the first command that fails; later commands are not run.
     */
    public function abortOnError(bool $abort = true): self
    {
        $this->abortOnError = $abort;

        return $this;
    }

    /**
     * Seconds to wait for the whole batch, when it needs longer than the connection's timeout.
     */
    public function timeout(int $seconds): self
    {
        $this->timeout = $seconds;

        return $this;
    }

    /**
     * Send every command in one request. A command that fails does not throw
     * here: check $results->successful(), failures() or call throw().
     *
     * @throws WhmException when the batch request itself fails
     */
    public function send(): BatchResults
    {
        if ($this->commands === []) {
            return new BatchResults([], []);
        }

        $params = [
            'command' => array_map(self::encode(...), $this->commands),
            'abort_on_error' => $this->abortOnError,
        ];

        // A batch WHM marks failed but that still carries every command's result
        // comes back as a response; see WhmClient::interpret().
        $response = $this->client->call('batch', $params, timeout: $this->timeout);

        $results = $response->get('result');
        $responses = [];

        foreach (is_array($results) ? array_values($results) : [] as $result) {
            $responses[] = WhmResponse::fromArray(is_array($result) ? $result : []);
        }

        $results = new BatchResults($responses, array_column($this->commands, 'function'), array_column($this->commands, 'params'), $response);
        $failures = $results->failures();

        // The client fires nothing for "batch" itself: each command that changed something does.
        foreach ($responses as $index => $commandResponse) {
            ['function' => $function, 'params' => $commandParams] = $this->commands[$index] ?? ['function' => '', 'params' => []];

            if ($function !== '' && ! isset($failures[$index]) && Changes::made($function, $commandParams)) {
                $request = new WhmRequest($this->client->config()->name, $function, $commandParams);
                $this->client->dispatch(new WhmFunctionSucceeded($request->connection, $function, $request->redactedParams(), $request->redactedResponse($commandResponse)));
            }
        }

        return $results;
    }

    /**
     * "function?key=value&...", the form WHM's batch takes for each command.
     *
     * @param  array{function: string, params: array<string, mixed>}  $command
     */
    private static function encode(array $command): string
    {
        return $command['params'] === []
            ? $command['function']
            : $command['function'].'?'.http_build_query($command['params'], '', '&', PHP_QUERY_RFC3986);
    }
}
