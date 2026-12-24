<?php

namespace Test\Fei\ApiClient\Transport;

use Fei\ApiClient\Constants;
use Fei\ApiClient\RequestDescriptor;
use Fei\ApiClient\Transport\BeanstalkProxyTransport;
use Fei\ApiClient\Transport\TransportException;
use Pheanstalk\Exception\ConnectionException;
use Pheanstalk\Pheanstalk;
use Tests\Fei\ApiClient\FakeBeanstalkd;

class BeanstalkProxyTransportTest extends \Codeception\Test\Unit
{
    /**
     * @var \UnitTester
     */
    protected $tester;

    public function testSendQueuesTheRequestInTheDefaultTube()
    {
        $server = new FakeBeanstalkd();
        $transport = new BeanstalkProxyTransport([
            BeanstalkProxyTransport::OPTION_PHEANSTALK => Pheanstalk::createWithFactory($server)
        ]);
        $request = $this->createRequest();
        $payload = json_encode($request->toArray());

        $this->assertSame($transport, $transport->send($request));

        $this->assertSame([Constants::DEFAULT_BEANSTALK_TUBE => [1 => $payload]], $server->ready);
        // Same priority, delay and time to run as Pheanstalk 3 putInTube()
        $this->assertSame(
            ['use ' . Constants::DEFAULT_BEANSTALK_TUBE, 'put 1024 0 60 ' . strlen($payload)],
            $server->commands
        );
    }

    public function testSendQueuesTheRequestInTheConfiguredTube()
    {
        $server = new FakeBeanstalkd();
        $transport = new BeanstalkProxyTransport([
            BeanstalkProxyTransport::OPTION_PHEANSTALK => Pheanstalk::createWithFactory($server),
            BeanstalkProxyTransport::OPTION_TUBE => 'other-tube'
        ]);
        $request = $this->createRequest();

        $transport->send($request);

        $this->assertSame(['other-tube' => [1 => json_encode($request->toArray())]], $server->ready);
    }

    public function testSendManyQueuesEveryRequest()
    {
        $server = new FakeBeanstalkd();
        $transport = new BeanstalkProxyTransport([
            BeanstalkProxyTransport::OPTION_PHEANSTALK => Pheanstalk::createWithFactory($server)
        ]);
        $request = $this->createRequest();

        $this->assertSame($transport, $transport->sendMany([$request, $request]));

        $this->assertCount(2, $server->ready[Constants::DEFAULT_BEANSTALK_TUBE]);
    }

    public function testSendThrowsATransportExceptionWhenNoServerIsListening()
    {
        $server = new FakeBeanstalkd();
        $server->listening = false;
        $transport = new BeanstalkProxyTransport([
            BeanstalkProxyTransport::OPTION_PHEANSTALK => Pheanstalk::createWithFactory($server)
        ]);

        try {
            $transport->send($this->createRequest());
            $this->fail('A TransportException was expected');
        } catch (TransportException $exception) {
            $this->assertStringStartsWith('No beanstalk server is currently listening', $exception->getMessage());
            $this->assertInstanceOf(ConnectionException::class, $exception->getPrevious());
        }

        $this->assertSame([], $server->ready);
    }

    public function testSendQueuesTheRequestWhenTheConnectionWasLost()
    {
        $server = new FakeBeanstalkd();
        $server->lost = ['use'];
        $transport = new BeanstalkProxyTransport([
            BeanstalkProxyTransport::OPTION_PHEANSTALK => Pheanstalk::createWithFactory($server)
        ]);
        $request = $this->createRequest();
        $payload = json_encode($request->toArray());

        $transport->send($request);

        $this->assertSame([Constants::DEFAULT_BEANSTALK_TUBE => [1 => $payload]], $server->ready);
        $this->assertSame(
            [
                'use ' . Constants::DEFAULT_BEANSTALK_TUBE,
                'use ' . Constants::DEFAULT_BEANSTALK_TUBE,
                'put 1024 0 60 ' . strlen($payload)
            ],
            $server->commands
        );
    }

    public function testSendSelectsTheTubeAgainWhenThePutIsLost()
    {
        $server = new FakeBeanstalkd();
        $server->lost = ['put'];
        $transport = new BeanstalkProxyTransport([
            BeanstalkProxyTransport::OPTION_PHEANSTALK => Pheanstalk::createWithFactory($server),
            BeanstalkProxyTransport::OPTION_TUBE => 'other-tube'
        ]);
        $request = $this->createRequest();
        $payload = json_encode($request->toArray());

        $transport->send($request);

        // Not in the default tube of the new connection
        $this->assertSame(['other-tube' => [1 => $payload]], $server->ready);
        $this->assertSame(
            [
                'use other-tube',
                'put 1024 0 60 ' . strlen($payload),
                'use other-tube',
                'put 1024 0 60 ' . strlen($payload)
            ],
            $server->commands
        );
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
}
