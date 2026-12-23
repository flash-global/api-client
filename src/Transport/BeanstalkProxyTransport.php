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

        // Pheanstalk 8 no longer exposes its connection: the server is reached
        // by the first command, which fails when nothing is listening.
        try {
            $pheanstalk->useTube(new TubeName($this->getTube()));
        } catch (ConnectionException $exception) {
            throw new TransportException(
                sprintf('No beanstalk server is currently listening (%s)', $exception->getMessage()),
                0,
                $exception
            );
        }

        $pheanstalk->put(json_encode($requestDescriptor->toArray()));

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
