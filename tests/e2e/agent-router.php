<?php
// Nur für den lokalen Vertragstest (agent-contract.mjs): echte HTTP-Schicht der Agent-API mit lokalem JWKS statt Entra.
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
BlogSite\Env::load(dirname(__DIR__, 2) . '/config');
use BlogSite\Agents\{AgentApi, JobQueue, MachineTokenVerifier, Registry, Scheduler};
use BlogSite\Auth\HttpClient;

$pdo = BlogSite\Db::pdo();
$jwks = file_get_contents(__DIR__ . '/out/agent-jwks.json');
$http = new class($jwks) implements HttpClient {
    public function __construct(private string $j) {}
    public function get(string $url): string { return $this->j; }
    public function postForm(string $url, array $form): string { return ''; }
};
$now = static fn() => new DateTimeImmutable('now', new DateTimeZone('UTC'));
$limiter = new BlogSite\Security\RateLimiter($pdo, str_repeat('t', 40));
$api = new AgentApi(new JobQueue($pdo, $now), new Scheduler($pdo, $now, new DateTimeZone('Europe/Berlin')), new Registry($pdo, $now),
    new MachineTokenVerifier('tenant-contract', 'api://contract', $http), new BlogSite\Security\AuditLog($pdo, 'contract'), $limiter);
[$status, $body] = $api->handle($_SERVER['REQUEST_METHOD'], rtrim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/'), $_SERVER['HTTP_AUTHORIZATION'] ?? null, (string) file_get_contents('php://input'));
http_response_code($status);
header('Content-Type: application/json');
echo json_encode($body);
