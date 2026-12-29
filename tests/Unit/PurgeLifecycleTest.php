<?php

use craft\config\GeneralConfig;
use craft\controllers\AssetsController;
use craft\db\Connection;
use craft\elements\Asset;
use craft\events\ElementEvent;
use craft\events\ImageTransformerOperationEvent;
use craft\events\ModelEvent;
use craft\events\ReplaceAssetEvent;
use craft\fs\Local;
use craft\imagetransforms\ImageTransformer;
use craft\models\Volume;
use craft\models\VolumeFolder;
use craft\queue\Queue;
use craft\services\Assets;
use craft\services\Config;
use craft\services\Elements;
use craft\web\Application;
use craft\web\Request;
use craft\web\Response as WebResponse;
use craft\web\TemplateResponseBehavior;
use craft\web\TemplateResponseFormatter;
use craft\web\View;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Noo\CraftCdnAssetPurge\CdnAssetPurge;
use Noo\CraftCdnAssetPurge\CdnAssetPurgeService;
use Noo\CraftCdnAssetPurge\PurgeAssetUrlJob;
use Noo\CraftCdnAssetPurge\PurgeFailedException;
use yii\base\Action;
use yii\base\ActionEvent;
use yii\base\Event;
use yii\mutex\Mutex;
use yii\queue\ExecEvent;
use yii\queue\PushEvent;
use yii\queue\sync\Queue as ProxyQueue;

function shutDown(): void
{
    foreach ($GLOBALS['shutdownFunctions'] as $function) {
        $function();
    }
}

function installCraftQueue(Mutex $mutex): Queue
{
    $db = Craft::$app->getDb();
    $db->createCommand('CREATE TABLE queue (
        id INTEGER PRIMARY KEY, channel TEXT, job BLOB, description TEXT, timePushed INTEGER,
        ttr INTEGER, delay INTEGER, priority INTEGER, fail INTEGER DEFAULT 0, timeUpdated INTEGER,
        dateReserved TEXT, attempt INTEGER DEFAULT 0
    )')->execute();
    $queue = new Queue(['db' => $db, 'mutex' => $mutex]);
    Craft::$app->set('queue', $queue);
    return $queue;
}

beforeEach(function () {
    $GLOBALS['shutdownFunctions'] = [];
    $this->settings = ['apiKey' => 'test', 'filesystems' => ['images', 'renditions']];
    $this->config = $this->createStub(Config::class);
    $this->config->method('getGeneral')->willReturn(new GeneralConfig());
    $this->config->method('getConfigFromFile')->willReturnCallback(fn ($name) => match ($name) {
        'cdn-asset-purge' => $this->settings,
        'guzzle' => ['handler' => $this->handler],
    });
    $this->jobs = [];
    $this->queueError = null;
    $this->delays = [];
    $this->queue = $this->getMockBuilder(Queue::class)->disableOriginalConstructor()->onlyMethods(['push', 'delay'])->getMock();
    $this->queue->method('delay')->willReturnCallback(function ($seconds) {
        $this->delays[] = $seconds;
        return $this->queue;
    });
    $this->queue->method('push')->willReturnCallback(function (PurgeAssetUrlJob $job) {
        if ($this->queueError) {
            throw $this->queueError;
        }
        $this->jobs[] = $job;
        return (string) count($this->jobs);
    });
    $this->db = new Connection(['dsn' => 'sqlite::memory:']);
    $this->request = new yii\web\Request();
    $this->assets = $this->createStub(Assets::class);
    $app = $this->getMockBuilder(Application::class)->disableOriginalConstructor()
        ->onlyMethods(['getConfig', 'getDb', 'getAssets', 'getVersion', 'getView', 'handleRequest'])->getMock();
    $app->method('getConfig')->willReturn($this->config);
    $app->set('queue', $this->queue);
    $app->method('getDb')->willReturn($this->db);
    $app->set('request', $this->request);
    $app->method('getAssets')->willReturn($this->assets);
    $app->method('getVersion')->willReturn('5.0');
    Craft::$app = $app;

    $this->volume = $this->getMockBuilder(Volume::class)->disableOriginalConstructor()
        ->onlyMethods(['getFs', 'getTransformFs', 'getSubpath', 'getTransformSubpath'])->getMock();
    $this->volume->handle = 'editorial';
    foreach (['getFs' => 'images', 'getTransformFs' => 'renditions'] as $method => $handle) {
        $fs = $this->createStub(Local::class);
        $fs->handle = $handle;
        $fs->method('getRootUrl')->willReturn("https://{$handle}.example/");
        $this->volume->method($method)->willReturn($fs);
    }
    $this->volume->method('getSubpath')->willReturn('sub/');
    $this->volume->method('getTransformSubpath')->willReturn('transforms/');
    $this->asset = $this->createStub(Asset::class);
    $this->asset->method('getVolume')->willReturn($this->volume);
    $this->assetUrl = 'https://images.example/sub/hero.jpg';
    $this->asset->method('getUrl')->willReturnCallback(fn () => $this->assetUrl);
});

afterEach(function () {
    Event::offAll();
    Craft::$app = null;
});

it('batches committed asset and transform events once per request or worker job', function (array $scope) {
    $this->settings = ['apiKey' => 'test'] + $scope;
    new CdnAssetPurge('cdn-asset-purge');
    $tx = $this->db->beginTransaction();
    $replace = new ReplaceAssetEvent(['asset' => $this->asset]);
    Event::trigger(Assets::class, Assets::EVENT_AFTER_REPLACE_ASSET, $replace);
    Event::trigger(Assets::class, Assets::EVENT_AFTER_REPLACE_ASSET, $replace);
    Event::trigger(ImageTransformer::class, ImageTransformer::EVENT_DELETE_TRANSFORMED_IMAGE, new ImageTransformerOperationEvent([
        'asset' => $this->asset, 'path' => 'transforms\\gallery\\_hero\\two words.jpg',
    ]));
    Event::trigger(Application::class, Application::EVENT_AFTER_REQUEST);
    expect($this->jobs)->toBe([]);
    $tx->commit();
    expect($this->jobs)->toBe([]);
    Event::trigger(Queue::class, Queue::EVENT_AFTER_EXEC);
    Event::trigger(Application::class, Application::EVENT_AFTER_REQUEST);
    expect($this->jobs)->toHaveCount(1)
        ->and($this->jobs[0]->urls)->toBe([$this->assetUrl, 'https://renditions.example/transforms/gallery/_hero/two%20words.jpg']);
})->with([
    'filesystem handles' => [['filesystems' => ['images', 'renditions']]],
    'legacy volume handles' => [['volumes' => ['editorial']]],
]);

it('queues transforms deleted while the page template renders', function (bool $queueWorks, bool $sendLength) {
    $this->config->getGeneral()->sendContentLengthHeader = $sendLength;
    $request = $this->createStub(Request::class);
    $request->method('getIsSiteRequest')->willReturn(true);
    Craft::$app->set('request', $request);
    $queue = installCraftQueue($this->createStub(Mutex::class));
    $queue->on(Queue::EVENT_BEFORE_PUSH, function () {
        if ($this->queueError) {
            throw $this->queueError;
        }
    });
    $queue->on(Queue::EVENT_AFTER_PUSH, function (PushEvent $event) {
        $this->jobs[] = $event->job;
    });
    new CdnAssetPurge('cdn-asset-purge');
    $view = $this->getMockBuilder(View::class)->disableOriginalConstructor()
        ->onlyMethods(['renderTemplate', 'resolveTemplate', 'getTemplateMode', 'setTemplateMode'])->getMock();
    $view->method('getTemplateMode')->willReturn(View::TEMPLATE_MODE_SITE);
    $view->method('resolveTemplate')->willReturn('page.twig');
    $view->method('renderTemplate')->willReturnCallback(function () {
        foreach (['_card/hero.jpg', '_card/other.jpg', '_card/hero.jpg'] as $path) {
            Event::trigger(ImageTransformer::class, ImageTransformer::EVENT_DELETE_TRANSFORMED_IMAGE, new ImageTransformerOperationEvent([
                'asset' => $this->asset, 'path' => $path,
            ]));
        }
        return '<body>page café</body>';
    });
    $response = $this->getMockBuilder(WebResponse::class)->onlyMethods(['sendHeaders', 'sendContent'])
        ->setConstructorArgs([['charset' => 'UTF-8', 'version' => '1.1']])->getMock();
    $response->getHeaders()->set('content-type', 'text/html');
    $response->format = TemplateResponseFormatter::FORMAT;
    $response->formatters[TemplateResponseFormatter::FORMAT] = TemplateResponseFormatter::class;
    $response->attachBehavior(TemplateResponseBehavior::NAME, new TemplateResponseBehavior(['template' => 'page', 'variables' => [], 'templateMode' => null]));
    Craft::$app->set('response', $response);
    $this->queueError = $queueWorks ? null : new RuntimeException('queue is down');
    Craft::$app->method('getView')->willReturn($view);
    Craft::$app->method('handleRequest')->willReturn($response);

    Craft::setAlias('@web', 'https://site.example');
    try {
        Craft::$app->run();
    } finally {
        Craft::setAlias('@web', null);
    }

    expect($response->content)->toContain('page café')->toEndWith('</body>')
        ->and(str_contains($response->content, 'XMLHttpRequest'))->toBe($queueWorks)
        ->and($response->getHeaders()->get('Content-Length'))->toBe($sendLength ? (string) strlen($response->content) : null);
    $this->queueError = null;
    shutDown();
    expect($this->jobs)->toHaveCount(1)
        ->and($this->jobs[0]->urls)->toBe(['https://renditions.example/_card/hero.jpg', 'https://renditions.example/_card/other.jpg']);
})->with([
    'runner with content length' => [true, true],
    'runner without content length' => [true, false],
    'queue briefly unavailable' => [false, true],
]);

it('does not split the batch when a page template renders before the request ends', function () {
    new CdnAssetPurge('cdn-asset-purge');
    Craft::$app->state = Application::STATE_HANDLING_REQUEST;
    Event::trigger(Assets::class, Assets::EVENT_AFTER_REPLACE_ASSET, new ReplaceAssetEvent(['asset' => $this->asset]));
    Event::trigger(View::class, View::EVENT_AFTER_RENDER_PAGE_TEMPLATE);
    expect($this->jobs)->toBe([]);
    Event::trigger(Application::class, Application::EVENT_AFTER_REQUEST);
    expect($this->jobs)->toHaveCount(1);
});

it('purges the old rename URL and the captured delete URL, not a veto or rollback', function () {
    new CdnAssetPurge('cdn-asset-purge');
    $old = $this->assetUrl;
    Event::trigger($this->asset, Asset::EVENT_BEFORE_SAVE, new ModelEvent());
    $this->assetUrl = 'https://images.example/sub/renamed.jpg';
    Event::trigger($this->asset, Asset::EVENT_AFTER_SAVE, new ModelEvent());
    Event::trigger($this->asset, Asset::EVENT_BEFORE_DELETE, new ModelEvent());
    Event::trigger(Application::class, Application::EVENT_AFTER_REQUEST);
    expect($this->jobs)->toHaveCount(1)->and($this->jobs[0]->urls)->toBe([$old]);
    $tx = $this->db->beginTransaction();
    Event::trigger(Assets::class, Assets::EVENT_AFTER_REPLACE_ASSET, new ReplaceAssetEvent(['asset' => $this->asset]));
    $tx->rollBack();
    Event::trigger(Queue::class, Queue::EVENT_AFTER_ERROR);
    expect($this->jobs)->toHaveCount(1);
    Event::trigger($this->asset, Asset::EVENT_BEFORE_DELETE, new ModelEvent());
    $deleted = $this->assetUrl;
    $this->assetUrl = null;
    Event::trigger(Elements::class, Elements::EVENT_AFTER_DELETE_ELEMENT, new ElementEvent(['element' => $this->asset]));
    Event::trigger(Queue::class, Queue::EVENT_AFTER_EXEC);
    expect($this->jobs)->toHaveCount(2)->and($this->jobs[1]->urls)->toBe([$deleted]);
});

it('queues a committed delete at shutdown when a later one ends the request', function (bool $rolledBack) {
    new CdnAssetPurge('cdn-asset-purge');
    $delete = function () {
        Event::trigger($this->asset, Asset::EVENT_BEFORE_DELETE, new ModelEvent());
        $tx = $this->db->beginTransaction();
        Event::trigger(ImageTransformer::class, ImageTransformer::EVENT_DELETE_TRANSFORMED_IMAGE, new ImageTransformerOperationEvent([
            'asset' => $this->asset, 'path' => '_card/' . basename($this->assetUrl),
        ]));
        return $tx;
    };
    $delete()->commit();
    Event::trigger(Elements::class, Elements::EVENT_AFTER_DELETE_ELEMENT, new ElementEvent(['element' => $this->asset]));
    $committed = ['https://renditions.example/_card/hero.jpg', $this->assetUrl];

    $this->assetUrl = 'https://images.example/sub/locked.jpg';
    $tx = $delete();
    if ($rolledBack) {
        $tx->rollBack(); // Craft caught the exception and threw it again
    }

    shutDown();
    expect($this->jobs)->toHaveCount(1)->and($this->jobs[0]->urls)->toBe($committed)
        ->and($this->db->getTransaction())->toBeNull();
    shutDown();
    expect($this->jobs)->toHaveCount(1);
})->with(['uncaught exception' => true, 'fatal error or exit inside the transaction' => false]);

it('keeps committed URLs out of an unfinished transaction', function () {
    new CdnAssetPurge('cdn-asset-purge');
    Event::trigger(Assets::class, Assets::EVENT_AFTER_REPLACE_ASSET, new ReplaceAssetEvent(['asset' => $this->asset]));
    $this->db->beginTransaction();
    Event::trigger(Application::class, Application::EVENT_AFTER_REQUEST); // Craft::$app->end()
    expect($this->jobs)->toBe([]);
    shutDown();
    expect($this->jobs)->toHaveCount(1)->and($this->jobs[0]->urls)->toBe([$this->assetUrl]);
});

it('retries the proxy handoff without storing a second purge job', function (bool $render, bool $recovers, bool $workerRuns) {
    $this->config->getGeneral()->runQueueAutomatically = false;
    $mutex = $this->createStub(Mutex::class);
    $mutex->method('acquire')->willReturn(true);
    $queue = installCraftQueue($mutex);
    $queue->proxyQueue = new ProxyQueue();
    $attempts = [];
    $this->queueError = new RuntimeException('proxy is down');
    $queue->proxyQueue->on(Queue::EVENT_BEFORE_PUSH, function (PushEvent $event) use (&$attempts) {
        $attempts[] = [$event->job->jobId, $event->priority, $event->ttr];
        if ($this->queueError) {
            throw $this->queueError;
        }
    });
    // Record executions in place of sending requests to the CDN.
    $queue->on(Queue::EVENT_BEFORE_EXEC, function (ExecEvent $event) {
        $this->jobs[] = $event->job;
        $event->handled = true;
    }, null, false);
    new CdnAssetPurge('cdn-asset-purge');
    $queue->priority(42)->ttr(90);
    Event::trigger(Assets::class, Assets::EVENT_AFTER_REPLACE_ASSET, new ReplaceAssetEvent(['asset' => $this->asset]));

    if ($render) {
        Craft::$app->state = Application::STATE_SENDING_RESPONSE;
        Event::trigger(View::class, View::EVENT_AFTER_RENDER_PAGE_TEMPLATE);
    } else {
        expect(fn () => Event::trigger(Application::class, Application::EVENT_AFTER_REQUEST))->toThrow('proxy is down');
    }
    expect($queue->getTotalJobs())->toBe(1);
    if ($workerRuns) {
        $queue->executeJob();
    }
    $this->queueError = $recovers ? null : $this->queueError;
    Craft::getLogger()->messages = [];
    shutDown();
    expect($queue->getTotalJobs())->toBe($workerRuns ? 0 : 1);
    if ($recovers) {
        shutDown();
        $queue->proxyQueue->run();
        expect($this->jobs)->toHaveCount(1)->and($this->jobs[0]->urls)->toBe([$this->assetUrl]);
    } else {
        $errors = array_filter(Craft::getLogger()->messages, fn ($m) => $m[1] === yii\log\Logger::LEVEL_ERROR);
        expect($errors)->toHaveCount(1)->and(reset($errors)[0])->toContain($this->assetUrl);
    }
    expect($attempts)->toBe([['1', 42, 90], ['1', 42, 90]]);
})->with([
    'after request' => [false, true, false],
    'after rendering' => [true, true, false],
    'worker already ran the local job' => [false, true, true],
    'persistent outage' => [true, false, false],
]);

it('retries the full purge when a different job reached the proxy before the local failure', function () {
    $this->config->getGeneral()->runQueueAutomatically = false;
    $queue = installCraftQueue($this->createStub(Mutex::class));
    $queue->proxyQueue = new ProxyQueue();
    $other = new PurgeAssetUrlJob(['urls' => ['https://images.example/other.jpg']]);
    $before = function (PushEvent $event) use ($queue, $other) {
        if ($event->job !== $other) {
            $queue->push($other);
            throw new RuntimeException('local push failed');
        }
    };
    $queue->on(Queue::EVENT_BEFORE_PUSH, $before);
    new CdnAssetPurge('cdn-asset-purge');
    Event::trigger(Assets::class, Assets::EVENT_AFTER_REPLACE_ASSET, new ReplaceAssetEvent(['asset' => $this->asset]));
    expect(fn () => Event::trigger(Application::class, Application::EVENT_AFTER_REQUEST))->toThrow('local push failed');
    $queue->off(Queue::EVENT_BEFORE_PUSH, $before);
    shutDown();

    $jobs = $this->db->createCommand('SELECT job FROM queue ORDER BY id')->queryColumn();
    expect($jobs)->toHaveCount(2)->and($queue->serializer->unserialize($jobs[1])->urls)->toBe([$this->assetUrl]);
});

it('logs the URLs to purge manually when the queue is unavailable at shutdown', function () {
    $this->queueError = new RuntimeException('queue is down');
    new CdnAssetPurge('cdn-asset-purge');
    Event::trigger(Assets::class, Assets::EVENT_AFTER_REPLACE_ASSET, new ReplaceAssetEvent(['asset' => $this->asset]));
    Craft::getLogger()->messages = [];
    shutDown();
    $errors = array_filter(Craft::getLogger()->messages, fn ($message) => $message[1] === yii\log\Logger::LEVEL_ERROR);
    expect($errors)->toHaveCount(1)
        ->and(reset($errors)[0])->toContain('queue is down')->toContain($this->assetUrl);
});

it('does not confuse a source filesystem with its transform filesystem', function () {
    $this->settings['filesystems'] = ['images'];
    new CdnAssetPurge('cdn-asset-purge');
    Event::trigger(ImageTransformer::class, ImageTransformer::EVENT_DELETE_TRANSFORMED_IMAGE, new ImageTransformerOperationEvent([
        'asset' => $this->asset, 'path' => '_hero/hero.jpg',
    ]));
    Event::trigger(Application::class, Application::EVENT_AFTER_REQUEST);
    expect($this->jobs)->toBe([]);
});

it('purges only the old folder prefixes after a successful control-panel rename', function (int $status) {
    $folder = $this->createStub(VolumeFolder::class);
    $folder->parentId = 10;
    $folder->path = 'portfolio/old/';
    $folder->method('getVolume')->willReturn($this->volume);
    $this->assets->method('getFolderById')->willReturn($folder);
    $this->request->setBodyParams(['folderId' => '42']);
    new CdnAssetPurge('cdn-asset-purge');
    $action = $this->createStub(Action::class);
    $action->id = 'rename-folder';
    $event = new ActionEvent($action);
    Event::trigger(AssetsController::class, AssetsController::EVENT_BEFORE_ACTION, $event);
    $folder->path = 'portfolio/new/';
    $response = new yii\web\Response(['charset' => 'UTF-8', 'version' => '1.1']);
    $response->setStatusCode($status);
    $event->result = $response;
    Event::trigger(AssetsController::class, AssetsController::EVENT_AFTER_ACTION, $event);
    Event::trigger(Application::class, Application::EVENT_AFTER_REQUEST);
    expect($this->jobs[0]->urls ?? [])->toBe($status === 200 ? [
        'https://images.example/sub/portfolio/old/*', 'https://renditions.example/transforms/portfolio/old/*',
    ] : []);
})->with([200, 403]);

it('sends a bounded HTTP batch, requeues on 429 and fails on rejection', function (string $auth, string $header, string $value) {
    $history = [];
    $this->handler = HandlerStack::create(new MockHandler([new Response(429, ['Retry-After' => '25']), new Response(401)]));
    $this->handler->push(Middleware::history($history));
    $service = new CdnAssetPurgeService('https://purge.example/api', 'test', $auth);
    $urls = urls('asset', 51);
    $service->purgeUrls($urls);
    $request = $history[0]['request'];
    expect($request->getMethod())->toBe('POST')->and($request->getHeaderLine($header))->toBe($value)
        ->and(json_decode((string) $request->getBody(), true))->toBe(['urls' => array_slice($urls, 0, 50)])
        ->and($history[0]['options']['timeout'])->toBe(10)->and($history[0]['options']['connect_timeout'])->toBe(5)
        ->and($this->jobs)->toHaveCount(1)->and($this->jobs[0]->urls)->toBe($urls)->and($this->jobs[0]->attempt)->toBe(1);
    expect(fn () => $service->purgeUrls($urls))->toThrow(PurgeFailedException::class, 'HTTP 401');
})->with([['bearer', 'Authorization', 'Bearer test'], ['access_key', 'AccessKey', 'test']]);

it('sends one documented native purge and paces the untouched tail', function () {
    $history = [];
    $this->handler = HandlerStack::create(new MockHandler([new Response(200), new Response(429, ['Retry-After' => '45']), new Response(200)]));
    $this->handler->push(Middleware::history($history));
    $service = new CdnAssetPurgeService('https://api.bunny.net/purge?async=true', 'test', 'access_key');
    $exact = 'https://cdn.example/sub/one%20two.jpg?v=a%2Fb&color=r+g';
    $prefixes = ['https://cdn.example/docs/*', 'https://cdn.example/sub/*'];
    $service->purgeUrls([...$prefixes, $exact, $exact]);
    expect($this->jobs)->toHaveCount(1)->and($this->jobs[0]->urls)->toBe($prefixes)
        ->and($this->jobs[0]->attempt)->toBe(0);
    $service->purgeUrls($this->jobs[0]->urls);
    expect($this->jobs[1]->urls)->toBe($prefixes)->and($this->jobs[1]->attempt)->toBe(1);
    $service->purgeUrls($this->jobs[1]->urls, $this->jobs[1]->attempt);
    expect($this->jobs[2]->urls)->toBe([$prefixes[1]])->and($this->jobs[2]->attempt)->toBe(0)
        ->and($this->delays)->toBe([1, 45, 2]);
    foreach ($history as $i => $transaction) {
        $request = $transaction['request'];
        parse_str($request->getUri()->getQuery(), $query);
        expect($request->getMethod())->toBe('POST')->and($request->getUri()->getPath())->toBe('/purge')
            ->and($request->getHeaderLine('AccessKey'))->toBe('test')->and((string) $request->getBody())->toBe('')
            ->and($query)->toBe(['async' => 'true', 'url' => $i === 0 ? $exact : $prefixes[0]]);
    }
});

it('continues native purges only after URL-specific rejections', function (int $status, bool $continue) {
    $this->handler = HandlerStack::create(new MockHandler([new Response($status)]));
    $service = new CdnAssetPurgeService('https://api.bunny.net/purge', 'test', 'access_key');
    $urls = ['https://cdn.example/bad', 'https://cdn.example/good'];
    expect(fn () => $service->purgeUrls($urls, 2))->toThrow(PurgeFailedException::class, "HTTP $status");
    if ($continue) {
        expect($this->jobs)->toHaveCount(1)->and($this->jobs[0]->urls)->toBe([$urls[1]])
            ->and($this->jobs[0]->attempt)->toBe(0)->and($this->delays)->toBe([1]);
    } else {
        expect($this->jobs)->toBeEmpty();
    }
})->with([[400, true], [414, true], [422, true], [401, false], [403, false]]);
