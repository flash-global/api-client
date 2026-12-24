<?php

namespace Fei\ApiClient\Transport;

use Fei\ApiClient\Constants;
use Fei\ApiClient\RequestDescriptor;
use Pheanstalk\Exception\ConnectionException;
use Pheanstalk\Pheanstalk;
use Pheanstalk\Values\TubeName;

/**
 * Class BeanstalkProxyTransport
 *
 * @package Fei\ApiClient\Transport
 */
class BeanstalkProxyTransport extends AbstractTransport implements AsyncTransportInterface
{
    const OPTION_PHEANSTALK = 'pheanstalk';
    const OPTION_TUBE       = 'tube';

    /**
     * @var Pheanstalk
     */
    protected $pheanstalk;

    /**
     * @var string
     */
    protected $tube = Constants::DEFAULT_BEANSTALK_TUBE;

    /**
     * @param RequestDescriptor $requestDescriptor
     * @param int $flags
     * @return $this|\Fei\ApiClient\ResponseDescriptor
     * @throws TransportException
     */
    public function send(RequestDescriptor $requestDescriptor, $flags = 0)
    {
        $pheanstalk = $this->getPheanstalk();
        $tube = new TubeName($this->getTube());
        $payload = json_encode($requestDescriptor->toArray());

        // Pheanstalk 8 no longer exposes its connection: the server is reached
        // by the first command, which fails when nothing is listening. A
        // connection lost since the previous command is replaced on the next
        // command only (Pheanstalk 3 reconnected by itself): try once more.
        try {
            try {
                $pheanstalk->useTube($tube);
            } catch (ConnectionException $exception) {
                $pheanstalk->useTube($tube);
            }
        } catch (ConnectionException $exception) {
            throw new TransportException(
                sprintf('No beanstalk server is currently listening (%s)', $exception->getMessage()),
                0,
                $exception
            );
        }

        try {
            $pheanstalk->put($payload);
        } catch (ConnectionException $exception) {
            // The new connection starts on the default tube
            $pheanstalk->useTube($tube);
            $pheanstalk->put($payload);
        }

        return $this;
    }

    /**
     * @param array $requests
     * @return $this|mixed
     * @throws TransportException
     */
    public function sendMany(array $requests)
    {
        foreach ($requests as $request) {
            $this->send($request);
        }

        return $this;
    }


    /**
     * @return string
     */
    public function getTube()
    {
        return $this->tube;
    }

    /**
     * @param string $tube
     *
     * @return $this
     */
    public function setTube($tube)
    {
        $this->tube = $tube;

        return $this;
    }

    /**
     * @return Pheanstalk
     */
    public function getPheanstalk()
    {
        return $this->pheanstalk;
    }

    /**
     * @param Pheanstalk $pheanstalk
     *
     * @return $this
     */
    public function setPheanstalk($pheanstalk)
    {
        $this->pheanstalk = $pheanstalk;

        return $this;
    }
}
