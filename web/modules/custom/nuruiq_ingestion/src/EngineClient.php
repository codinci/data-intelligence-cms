<?php

declare(strict_types=1);

namespace Drupal\nuruiq_ingestion;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Site\Settings;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\MultipartStream;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Talks to the engine. Slow: never use it during a web request.
 */
final class EngineClient {

  public function __construct(
    private readonly ClientInterface $httpClient,
    private readonly TimeInterface $time,
    #[Autowire(service: 'logger.channel.default')]
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Whether this site has an engine to talk to.
   */
  public function isConfigured(): bool {
    $settings = $this->settings();
    return $settings['url'] !== '' && $settings['key_id'] !== '' && $settings['secret'] !== '';
  }

  /**
   * Registers a published revision.
   */
  public function register(array $metadata, string $uri, string $correlation_id): EngineResponse {
    $body = new MultipartStream([
      [
        'name' => 'metadata',
        'contents' => Json::encode($metadata),
        'headers' => ['Content-Type' => 'application/json'],
      ],
      [
        'name' => 'file',
        // Read from disk while sending, so a large file does not fill memory.
        'contents' => Utils::streamFor(Utils::tryFopen($uri, 'rb')),
        // A fixed name: the real one is in the metadata, where it is signed
        // and cannot break the multipart headers.
        'filename' => 'document',
        'headers' => ['Content-Type' => 'application/octet-stream'],
      ],
    ]);
    return $this->request('POST', '/v1/documents', $correlation_id, $body, [
      'Content-Type' => 'multipart/form-data; boundary=' . $body->getBoundary(),
    ]);
  }

  /**
   * Withdraws a document: this revision and everything before it.
   */
  public function remove(string $uuid, int $vid, string $correlation_id): EngineResponse {
    return $this->request('DELETE', "/v1/documents/$uuid/revisions/$vid", $correlation_id, Utils::streamFor(''));
  }

  /**
   * Asks to read a document again that the engine has.
   */
  public function reprocess(string $uuid, int $vid, string $correlation_id): EngineResponse {
    return $this->request('POST', "/v1/documents/$uuid/revisions/$vid/reprocess", $correlation_id, Utils::streamFor(''));
  }

  /**
   * Asks for the state of a document.
   */
  public function status(string $uuid, string $correlation_id): EngineResponse {
    return $this->request('GET', "/v1/documents/$uuid/status", $correlation_id, Utils::streamFor(''));
  }

  /**
   * Asks for one page of the figures in a document.
   */
  public function figures(string $uuid, string $status, int $after, string $correlation_id): EngineResponse {
    return $this->post("/v1/documents/$uuid/observations/search", $correlation_id, [
      'status' => $status,
      'after' => $after,
      'limit' => 100,
    ]);
  }

  /**
   * Passes on what a person decided about some figures.
   */
  public function review(string $uuid, FigureDecision $decision, string $correlation_id): EngineResponse {
    return $this->post("/v1/documents/$uuid/observations/review", $correlation_id, [
      'decision_id' => $decision->uuid,
      'ids' => $decision->ids,
      'decision' => $decision->decision,
      'reviewer' => $decision->reviewer,
    ]);
  }

  /**
   * Sends one signed request with a JSON body.
   */
  private function post(string $path, string $correlation_id, array $body): EngineResponse {
    return $this->request('POST', $path, $correlation_id, Utils::streamFor(Json::encode($body)), [
      'Content-Type' => 'application/json',
    ]);
  }

  /**
   * Sends one signed request.
   */
  private function request(string $method, string $path, string $correlation_id, StreamInterface $body, array $headers = []): EngineResponse {
    $settings = $this->settings();
    $hash = Utils::hash($body, 'sha256');
    $headers += RequestSigner::headers($settings['secret'], $settings['key_id'], $method, $path, $hash, $this->time->getCurrentTime());
    try {
      $response = $this->httpClient->request($method, rtrim($settings['url'], '/') . $path, [
        'headers' => $headers + [
          'Accept' => 'application/json',
          'X-Correlation-ID' => $correlation_id,
        ],
        'body' => $body,
        'connect_timeout' => 5,
        'timeout' => 60,
        // A redirect would carry the document to an unsigned address.
        'allow_redirects' => FALSE,
        'http_errors' => FALSE,
      ]);
      $data = Json::decode((string) $response->getBody());
    }
    catch (GuzzleException $exception) {
      $this->logger->warning('The engine did not answer: @message (@correlation_id)', [
        '@message' => $exception->getMessage(),
        '@correlation_id' => $correlation_id,
      ]);
      return new EngineResponse(0);
    }
    return new EngineResponse($response->getStatusCode(), is_array($data) ? $data : []);
  }

  /**
   * Returns the connection settings, which come from settings.php.
   *
   * @return array{url: string, key_id: string, secret: string}
   *   The settings; empty strings when missing.
   */
  private function settings(): array {
    return Settings::get('nuruiq_engine', []) + ['url' => '', 'key_id' => '', 'secret' => ''];
  }

}
