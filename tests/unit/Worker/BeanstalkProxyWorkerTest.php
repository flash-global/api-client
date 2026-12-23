<?php

namespace Test\Fei\ApiClient\Worker;

use Fei\ApiClient\Constants;
use Fei\ApiClient\RequestDescriptor;
use Fei\ApiClient\ResponseDescriptor;
use Fei\ApiClient\Transport\SyncTransportInterface;
use Fei\ApiClient\Transport\TransportException;
use Fei\ApiClient\Worker\BeanstalkProxyWorker;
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
                'reserve',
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
