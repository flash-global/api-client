<?php

namespace Tests\Fei\ApiClient;

use Pheanstalk\Contract\SocketFactoryInterface;
use Pheanstalk\Contract\SocketInterface;
use Pheanstalk\Exception\ConnectionException;
use Pheanstalk\Values\Timeout;

/**
 * In-memory stand-in for a beanstalkd server.
 *
 * Pheanstalk is a final class since its version 5 and cannot be mocked: tests
 * give it this socket factory instead, which answers the few commands the
 * package uses the way a real server does.
 */
class FakeBeanstalkd implements SocketFactoryInterface, SocketInterface
{
    /**
     * @var bool false makes every connection attempt fail
     */
    public $listening = true;

    /**
     * @var string[] names of the commands whose next occurrence is lost with its connection
     */
    public $lost = [];

    /**
     * @var array jobs another client queues once a reserve command found nothing: [[tube name, data]]
     */
    public $late = [];

    /**
     * @var string[] command lines received, in order
     */
    public $commands = [];

    /**
     * @var array ready jobs: tube name => [job id => data]
     */
    public $ready = [];

    /**
     * @var array reserved jobs: job id => data
     */
    public $reserved = [];

    /**
     * @var int[] ids of deleted jobs
     */
    public $deleted = [];

    /**
     * @var int[] ids of buried jobs
     */
    public $buried = [];

    private $used = 'default';
    private $watched = ['default'];
    private $nextId = 1;
    private $output = '';

    public function create(): SocketInterface
    {
        if (!$this->listening) {
            throw new ConnectionException(111, 'Connection refused');
        }

        return $this;
    }

    /**
     * Queues a ready job, as another client of the server would do.
     *
     * @param string $tube
     * @param string $data
     *
     * @return int the job id
     */
    public function addJob($tube, $data)
    {
        $id = $this->nextId++;
        $this->ready[$tube][$id] = $data;

        return $id;
    }

    public function write(string $data): void
    {
        list($line, $rest) = explode("\r\n", $data, 2);
        $this->commands[] = $line;
        $arguments = explode(' ', $line);

        $lost = array_search($arguments[0], $this->lost, true);

        if ($lost !== false) {
            unset($this->lost[$lost]);

            throw new ConnectionException(104, 'Connection reset by peer');
        }

        switch (array_shift($arguments)) {
            case 'use':
                $this->used = $arguments[0];
                $this->output .= 'USING ' . $this->used . "\r\n";
                break;
            case 'put':
                $id = $this->addJob($this->used, substr($rest, 0, (int) $arguments[3]));
                $this->output .= 'INSERTED ' . $id . "\r\n";
                break;
            case 'watch':
                if (!in_array($arguments[0], $this->watched, true)) {
                    $this->watched[] = $arguments[0];
                }
                $this->output .= 'WATCHING ' . count($this->watched) . "\r\n";
                break;
            case 'ignore':
                $this->watched = array_values(array_diff($this->watched, [$arguments[0]]));
                $this->output .= 'WATCHING ' . count($this->watched) . "\r\n";
                break;
            case 'list-tubes-watched':
                $yaml = "---\n- " . implode("\n- ", $this->watched) . "\n";
                $this->output .= 'OK ' . strlen($yaml) . "\r\n" . $yaml . "\r\n";
                break;
            case 'reserve':
            case 'reserve-with-timeout':
                $this->reserve();
                break;
            case 'delete':
                unset($this->reserved[(int) $arguments[0]]);
                $this->deleted[] = (int) $arguments[0];
                $this->output .= "DELETED\r\n";
                break;
            case 'bury':
                unset($this->reserved[(int) $arguments[0]]);
                $this->buried[] = (int) $arguments[0];
                $this->output .= "BURIED\r\n";
                break;
            default:
                $this->output .= "UNKNOWN_COMMAND\r\n";
        }
    }

    public function read(int $length): string
    {
        $data = substr($this->output, 0, $length);
        $this->output = (string) substr($this->output, $length);

        return $data;
    }

    public function getLine(?Timeout $readTimeout = null): string
    {
        list($line, $this->output) = explode("\r\n", $this->output, 2);

        return $line;
    }

    public function disconnect(): void
    {
        // A new connection uses and watches the default tube only
        $this->used = 'default';
        $this->watched = ['default'];
        $this->output = '';
    }

    private function reserve()
    {
        foreach ($this->watched as $tube) {
            foreach (isset($this->ready[$tube]) ? $this->ready[$tube] : [] as $id => $data) {
                unset($this->ready[$tube][$id]);
                $this->reserved[$id] = $data;
                $this->output .= 'RESERVED ' . $id . ' ' . strlen($data) . "\r\n" . $data . "\r\n";

                return;
            }
        }

        // A real server would block here until a job is ready or the timeout expires.
        $this->output .= "TIMED_OUT\r\n";

        foreach ($this->late as list($tube, $data)) {
            $this->addJob($tube, $data);
        }

        $this->late = [];
    }
}
