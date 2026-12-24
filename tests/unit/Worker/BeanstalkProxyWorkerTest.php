<?php

namespace Test\Fei\ApiClient\Worker;

use Fei\ApiClient\Constants;
use Fei\ApiClient\RequestDescriptor;
use Fei\ApiClient\ResponseDescriptor;
use Fei\ApiClient\Transport\SyncTransportInterface;
use Fei\ApiClient\Transport\TransportException;
use Fei\ApiClient\Worker\BeanstalkProxyWorker;
use Pheanstalk\Exception\ConnectionException;
use Pheanstalk\Pheanstalk;
use Tests\Fei\ApiClient\FakeBeanstalkd;

class BeanstalkProxyWorkerTest extends \Codeception\Test\Unit
{
    /**
     * @var \UnitTester
     */
    protected $tester;

    public function testRunSendsTheQueuedRequestAndDeletesTheJob()
    {
        $server = new FakeBeanstalkd();
        $request = $this->createRequest();
        $id = $server->addJob(Constants::DEFAULT_BEANSTALK_TUBE, json_encode($request->toArray()));

        $transport = $this->createMock(SyncTransportInterface::class);
        $transport->expects($this->once())->method('send')->with($request)->willReturn($this->createResponse(200));

        $this->createWorker($server, $transport)->run();

        $this->assertSame([$id], $server->deleted);
        $this->assertSame([], $server->buried);
        // Only the worker tube is watched, as Pheanstalk 3 reserveFromTube() did
        $this->assertSame(
            [
                'watch ' . Constants::DEFAULT_BEANSTALK_TUBE,
                'list-tubes-watched',
                'ignore default',
                'reserve-with-timeout 60',
                'delete ' . $id
            ],
            $server->commands
        );
    }

    public function testRunReservesFromTheConfiguredTubeOnly()
    {
        $server = new FakeBeanstalkd();
        $request = $this->createRequest();
        $server->addJob('default', '{"url": "http://localhost/not-for-this-worker"}');
        $id = $server->addJob('other-tube', json_encode($request->toArray()));

        $transport = $this->createMock(SyncTransportInterface::class);
        $transport->expects($this->once())->method('send')->with($request)->willReturn($this->createResponse(200));

        $this->createWorker($server, $transport)->setTube('other-tube')->run();

        $this->assertSame([$id], $server->deleted);
        $this->assertCount(1, $server->ready['default']);
    }

    public function testRunBuriesTheJobWhenTheResponseIsNotASuccess()
    {
        $server = new FakeBeanstalkd();
        $id = $server->addJob(Constants::DEFAULT_BEANSTALK_TUBE, json_encode($this->createRequest()->toArray()));

        $transport = $this->createMock(SyncTransportInterface::class);
        $transport->expects($this->once())->method('send')->willReturn($this->createResponse(500));

        $this->createWorker($server, $transport)->run();

        $this->assertSame([], $server->deleted);
        $this->assertSame([$id], $server->buried);
    }

    public function testRunKeepsTheJobWhenTheTransportFails()
    {
        $server = new FakeBeanstalkd();
        $id = $server->addJob(Constants::DEFAULT_BEANSTALK_TUBE, json_encode($this->createRequest()->toArray()));

        $transport = $this->createMock(SyncTransportInterface::class);
        $transport->expects($this->once())->method('send')->willThrowException(new TransportException('down'));

        $this->createWorker($server, $transport)->run();

        $this->assertSame([], $server->deleted);
        $this->assertSame([], $server->buried);
        $this->assertSame([$id], array_keys($server->reserved));
    }

    public function testRunWaitsUntilAJobIsReady()
    {
        $server = new FakeBeanstalkd();
        $request = $this->createRequest();
        $server->late[] = [Constants::DEFAULT_BEANSTALK_TUBE, json_encode($request->toArray())];

        $transport = $this->createMock(SyncTransportInterface::class);
        $transport->expects($this->once())->method('send')->with($request)->willReturn($this->createResponse(200));

        $this->createWorker($server, $transport)->run();

        $this->assertSame([1], $server->deleted);
        // Pheanstalk 8 gives up a plain reserve after 10 seconds: the worker asks again instead of failing
        $this->assertSame(
            [
                'watch ' . Constants::DEFAULT_BEANSTALK_TUBE,
                'list-tubes-watched',
                'ignore default',
                'reserve-with-timeout 60',
                'watch ' . Constants::DEFAULT_BEANSTALK_TUBE,
                'list-tubes-watched',
                'reserve-with-timeout 60',
                'delete 1'
            ],
            $server->commands
        );
    }

    public function testRunReservesAgainWhenTheConnectionIsLost()
    {
        $server = new FakeBeanstalkd();
        $server->lost = ['reserve-with-timeout'];
        $request = $this->createRequest();
        $id = $server->addJob(Constants::DEFAULT_BEANSTALK_TUBE, json_encode($request->toArray()));

        $transport = $this->createMock(SyncTransportInterface::class);
        $transport->expects($this->once())->method('send')->with($request)->willReturn($this->createResponse(200));

        $this->createWorker($server, $transport)->run();

        $this->assertSame([$id], $server->deleted);
        // The new connection watches the default tube: the worker tube is selected again
        $this->assertSame(
            [
                'watch ' . Constants::DEFAULT_BEANSTALK_TUBE,
                'list-tubes-watched',
                'ignore default',
                'reserve-with-timeout 60',
                'watch ' . Constants::DEFAULT_BEANSTALK_TUBE,
                'list-tubes-watched',
                'ignore default',
                'reserve-with-timeout 60',
                'delete ' . $id
            ],
            $server->commands
        );
    }

    public function testRunFailsWhenTheConnectionIsLostTwice()
    {
        $server = new FakeBeanstalkd();
        $server->lost = ['watch', 'watch'];
        $server->addJob(Constants::DEFAULT_BEANSTALK_TUBE, json_encode($this->createRequest()->toArray()));

        $transport = $this->createMock(SyncTransportInterface::class);
        $transport->expects($this->never())->method('send');

        $this->expectException(ConnectionException::class);

        $this->createWorker($server, $transport)->run();
    }

    public function testRunDeletesTheJobAgainWhenTheConnectionIsLost()
    {
        $server = new FakeBeanstalkd();
        $server->lost = ['delete'];
        $id = $server->addJob(Constants::DEFAULT_BEANSTALK_TUBE, json_encode($this->createRequest()->toArray()));

        $transport = $this->createMock(SyncTransportInterface::class);
        $transport->expects($this->once())->method('send')->willReturn($this->createResponse(200));

        $this->createWorker($server, $transport)->run();

        $this->assertSame([$id], $server->deleted);
        $this->assertSame([], $server->buried);
        $this->assertSame(['delete ' . $id, 'delete ' . $id], array_slice($server->commands, -2));
    }

    /**
     * @param FakeBeanstalkd $server
     * @param SyncTransportInterface $transport
     *
     * @return BeanstalkProxyWorker
     */
    protected function createWorker(FakeBeanstalkd $server, SyncTransportInterface $transport)
    {
        return (new BeanstalkProxyWorker())
            ->setPheanstalk(Pheanstalk::createWithFactory($server))
            ->setTransport($transport);
    }

    /**
     * @return RequestDescriptor
     */
    protected function createRequest()
    {
        $request = new RequestDescriptor();
        $request->setUrl('http://localhost:8080/api/notifications');
        $request->setMethod('POST');
        $request->addBodyParam('notification', '{"message": "notification message"}');

        return $request;
    }

    /**
     * @param int $code
     *
     * @return ResponseDescriptor
     */
    protected function createResponse($code)
    {
        $response = new ResponseDescriptor();
        $response->setCode($code);

        return $response;
    }
}
