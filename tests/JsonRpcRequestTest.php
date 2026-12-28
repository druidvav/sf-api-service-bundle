<?php

declare(strict_types=1);

use Druidvav\ApiServiceBundle\ApiServiceContainer;
use Druidvav\ApiServiceBundle\DependencyInjection\DvApiServiceExtension;
use Druidvav\ApiServiceBundle\Event\ApiRequestEvent;
use Druidvav\ApiServiceBundle\Exception\JsonRpcException;
use Druidvav\ApiServiceBundle\JsonRpcRequest;
use Druidvav\ApiServiceBundle\JsonRpcResponse;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;

$autoload = $argv[1] ?? dirname(__DIR__).'/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "Pass the path to a Composer autoload.php file as the first argument.\n");
    exit(1);
}
require $autoload;

// Composer registers its loader with prepend=true; put this checkout first.
spl_autoload_register(static function (string $class): void {
    $prefix = 'Druidvav\\ApiServiceBundle\\';
    if (0 !== strpos($class, $prefix)) {
        return;
    }

    $file = dirname(__DIR__).'/src/Druidvav/ApiServiceBundle/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
    if (is_file($file)) {
        require $file;
    }
}, true, true);

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function httpRequest(string $body, string $method = 'POST', array $server = []): Request
{
    return Request::create('/api', $method, [], [], [], $server + ['CONTENT_TYPE' => 'application/json'], $body);
}

function expectError(JsonRpcRequest $request, string $body, int $code): void
{
    try {
        $request->parseRequest(httpRequest($body));
    } catch (\Druidvav\ApiServiceBundle\Exception\JsonRpcExceptionInterface $error) {
        check($code === $error->getCode(), "Expected error $code for $body; got {$error->getCode()}");
        return;
    }

    throw new RuntimeException("Expected error $code for $body");
}

$request = new JsonRpcRequest();
$request->parseRequest(httpRequest('{"jsonrpc":"2.0","id":0,"method":"item.get","params":{}}'));
check(0 === $request->getId(), 'Integer zero ID must be accepted');
check('item.get' === $request->getMethod(), 'Method should be retained');
check(true === $request->isAssociative(), 'Empty object params are named');
check([] === $request->getParams(), 'Compatibility params should be an array');

$request->parseRequest(httpRequest('{"jsonrpc":"2.0","id":"0","method":"item.get","params":[{"nested":{}},[]]}'));
check('0' === $request->getId(), 'String zero ID must be accepted');
check(false === $request->isAssociative(), 'Array params are positional');
check([] === $request->getParam(0)['nested'], 'Nested empty objects decode as arrays');
check([] === $request->getParam(1), 'Nested empty arrays decode as arrays');

$request->parseRequest(httpRequest('{"jsonrpc":"2.0","id":7,"method":"item.get","params":{"0":"first","1":"second"}}'));
check(true === $request->isAssociative(), 'Numeric object keys must still be named params');
check('first' === $request->getParam(0), 'Compatibility access must support numeric object keys');

$request->parseRequest(httpRequest('{"jsonrpc":"2.0","id":8,"method":"item.get","params":[]}'));
check(false === $request->isAssociative(), 'Empty array params are positional');

foreach (['{', '', '{"jsonrpc":'] as $body) {
    expectError($request, $body, -32700);
}
foreach (['null', '[]', '42', '"hello"', '{}', '{"jsonrpc":"1.0","id":1,"method":"m","params":{}}', '{"jsonrpc":2,"id":1,"method":"m","params":{}}', '{"jsonrpc":"2.0","method":"m","params":{}}', '{"jsonrpc":"2.0","id":null,"method":"m","params":{}}', '{"jsonrpc":"2.0","id":true,"method":"m","params":{}}', '{"jsonrpc":"2.0","id":1.5,"method":"m","params":{}}', '{"jsonrpc":"2.0","id":1,"method":1,"params":{}}', '{"jsonrpc":"2.0","id":1,"method":" ","params":{}}', '{"jsonrpc":"2.0","id":1,"method":"m"}'] as $body) {
    expectError($request, $body, -32600);
}
foreach (['null', 'true', '1', '"value"'] as $params) {
    expectError($request, '{"jsonrpc":"2.0","id":1,"method":"m","params":'.$params.'}', -32602);
}

foreach ([0, 1] as $id) {
    expectError($request, '{"jsonrpc":"2.0","id":'.$id.',"method":"audit.log","params":null}', -32602);
    check($id === $request->getId(), 'Valid ID must be retained for invalid-params response');
    check('audit.log' === $request->getMethod(), 'Valid method must be retained for audit context');
    check([] === $request->getParams(), 'Invalid params must not remain available');

    $response = new JsonRpcResponse($request);
    $response->setError('Invalid params', -32602);
    $responseBody = json_decode($response->getHttpResponse()->getContent(), true);
    check($id === $responseBody['id'], 'Default response must correlate invalid params with request ID');
    check(-32602 === $responseBody['error']['code'], 'Default response must preserve invalid-params code');
}

expectError($request, '{"jsonrpc":"2.0","id":null,"method":"audit.log","params":{}}', -32600);
check(null === $request->getId() && null === $request->getMethod(), 'Invalid ID must not become response context');

$request->parseRequest(httpRequest('{"jsonrpc":"2.0","id":9,"method":"before","params":{"x":1}}'));
$request->addObject(new stdClass());
expectError($request, '{', -32700);
check(null === $request->getId() && null === $request->getMethod(), 'Failed parse must clear ID and method');
check([] === $request->getParams(), 'Failed parse must clear params');
check(null === $request->isAssociative(), 'Failed parse must clear parameter kind');
check(null === $request->getObject(stdClass::class), 'Failed parse must clear attached objects');

$unversionedBody = '{"id":7,"method":"item.get","params":{"code":"A1"}}';
expectError($request, $unversionedBody, -32600);

$request->setJsonRpcVersionRequired(false);
$request->parseRequest(httpRequest($unversionedBody));
check(7 === $request->getId(), 'Compatibility mode must retain the ID');
check('item.get' === $request->getMethod(), 'Compatibility mode must retain the method');
check(true === $request->isAssociative(), 'Compatibility mode must keep named params');
check(['code' => 'A1'] === $request->getParams(), 'Compatibility mode must retain parameter values');
$request->parseRequest(httpRequest('{"id":"0","method":"item.get","params":["A1"]}'));
check(false === $request->isAssociative(), 'Compatibility mode must keep positional params');
$request->parseRequest(httpRequest('{"jsonrpc":"2.0","id":7,"method":"item.get","params":{}}'));

foreach (['null', 'true', '2.0', '"1.0"', '"3.0"', '[]', '{}'] as $version) {
    expectError($request, '{"jsonrpc":'.$version.',"id":7,"method":"item.get","params":{}}', -32600);
}
expectError($request, '{"method":"item.get","params":{}}', -32600);
expectError($request, '{"id":7,"params":{}}', -32600);
expectError($request, '{"id":7,"method":"item.get"}', -32600);
expectError($request, '{"id":7,"method":"item.get","params":null}', -32602);

class CustomJsonRpcRequest extends JsonRpcRequest
{
    public array $options;

    public function __construct(array $options = ['custom' => true])
    {
        $this->options = $options;
    }
}

$logger = new NullLogger();
$dispatcher = new EventDispatcher();
$dispatcher->addListener(ApiRequestEvent::NAME, static function (ApiRequestEvent $event): void {
    if ('Bearer test' !== $event->getHttpRequest()->headers->get('Authorization')) {
        throw new JsonRpcException('Unauthorized', -32001);
    }
});

foreach ([[], ['strict_mode' => true], ['strict_mode' => false], ['strict_mode' => false, 'request_class' => CustomJsonRpcRequest::class]] as $config) {
    $container = new ContainerBuilder();
    $container->set('logger', $logger);
    $container->set('event_dispatcher', $dispatcher);
    (new DvApiServiceExtension())->load([$config], $container);
    $apiService = $container->get(ApiServiceContainer::class);
    $container->set('items', new class {
        public function get(JsonRpcRequest $request): array
        {
            return [$request->getParam('code'), $request instanceof CustomJsonRpcRequest ? $request->options : []];
        }
    });
    $apiService->registerMethod('item.get', 'items', 'get', [['className' => JsonRpcRequest::class]]);

    $authorized = httpRequest($unversionedBody, 'POST', ['HTTP_AUTHORIZATION' => 'Bearer test']);
    $result = json_decode($apiService->handleRequest($authorized, $logger)->getContent(), true);
    if ($config['strict_mode'] ?? true) {
        check(-32600 === $result['error']['code'], 'Symfony strict mode must reject an omitted version');
        continue;
    }

    $expectedOptions = isset($config['request_class']) ? ['custom' => true] : [];
    check(['jsonrpc' => '2.0', 'id' => 7, 'result' => ['A1', $expectedOptions]] === $result, 'Symfony compatibility mode must dispatch a request with an omitted version');
    $unauthorized = json_decode($apiService->handleRequest(httpRequest($unversionedBody), $logger)->getContent(), true);
    check(-32001 === $unauthorized['error']['code'], 'Compatibility mode must dispatch request authentication');
    $wrongMethod = json_decode($apiService->handleRequest(httpRequest($unversionedBody, 'GET'), $logger)->getContent(), true);
    check(-32700 === $wrongMethod['error']['code'], 'Compatibility mode must require POST');
}

echo "JsonRpcRequest regression checks passed.\n";
