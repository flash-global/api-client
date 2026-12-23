<?php

namespace Fei\ApiClient\Transport\Psr7;

use Fei\ApiClient\RequestDescriptor;
use GuzzleHttp\Psr7\Request;
use Psr\Http\Message\RequestInterface;

/**
 * Class RequestFactory
 *
 * @package Fei\ApiClient\Transport\Psr7
 */
class RequestFactory
{
    /**
     * @param RequestDescriptor $descriptor
     *
     * @return RequestInterface
     */
    public function create(RequestDescriptor $descriptor)
    {
        $method = strtolower($descriptor->getMethod());

        if (!method_exists($this, $method)) {
            return $this->defaultRequest($descriptor);
        }

        return $this->$method($descriptor);
    }

    /**
     * @param RequestDescriptor $descriptor
     *
     * @return RequestInterface
     */
    protected function get(RequestDescriptor $descriptor)
    {
        return new Request(
            $descriptor->getMethod(),
            (string) $descriptor->getUrl(),
            $this->normalizeHeaders($descriptor->getHeaders())
        );
    }

    /**
     * @param RequestDescriptor $descriptor
     *
     * @return RequestInterface
     */
    protected function post(RequestDescriptor $descriptor)
    {
        if (!array_key_exists('Content-Type', $descriptor->getHeaders()) && !empty($descriptor->getBodyParams())) {
            $descriptor->addHeader('Content-Type', 'application/x-www-form-urlencoded');
        }
        
        $request = new Request(
            $descriptor->getMethod(),
            (string) $descriptor->getUrl(),
            $this->normalizeHeaders($descriptor->getHeaders()),
            $descriptor->fetchBody()
        );

        return $request;
    }

    /**
     * @param RequestDescriptor $descriptor
     *
     * @return RequestInterface
     */
    protected function defaultRequest(RequestDescriptor $descriptor)
    {
        return new Request(
            $descriptor->getMethod(),
            (string) $descriptor->getUrl(),
            $this->normalizeHeaders($descriptor->getHeaders()),
            $descriptor->fetchBody()
        );
    }

    /**
     * Casts header values to strings, as guzzlehttp/psr7 1.x did by itself.
     *
     * guzzlehttp/psr7 3 only accepts strings (or arrays of strings): integers,
     * booleans and null, which were sent as their string value so far, would
     * otherwise be refused.
     *
     * @param array $headers
     *
     * @return array
     */
    protected function normalizeHeaders($headers)
    {
        foreach ($headers as $name => $value) {
            if (is_array($value)) {
                foreach ($value as $key => $item) {
                    if (is_scalar($item) || is_null($item)) {
                        $value[$key] = (string) $item;
                    }
                }
                $headers[$name] = $value;
            } elseif (is_scalar($value) || is_null($value)) {
                $headers[$name] = (string) $value;
            }
        }

        return $headers;
    }
}
