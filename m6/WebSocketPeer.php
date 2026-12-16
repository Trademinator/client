<?php
declare(strict_types=1);

namespace Trademinator\Client\M6;

use Ratchet\RFC6455\Messaging\{CloseFrameChecker, Frame, FrameInterface, Message, MessageBuffer, MessageInterface};
use React\Socket\ConnectionInterface;

/** Bound memory and work separately for each browser, including stalled readers. */
final class WebSocketPeer
{
    private const MAX_REPLY = 524288;
    private readonly MessageBuffer $frames;
    private readonly string $ip;
    private bool $blocked = false;
    private string $pending = '';
    private int $window = 0;
    private int $received = 0;
    private int $missed = 0;

    public function __construct(
        private readonly ConnectionInterface $conn,
        private readonly string $id,
        private readonly \SplQueue $inbox
    ) {
        $this->ip = trim(parse_url($conn->getRemoteAddress(), PHP_URL_HOST), '[]');
        $this->frames = new class(
            new CloseFrameChecker(), $this->message(...), $this->control(...), true, null, 32768, 32768
        ) extends MessageBuffer {
            // A byte limit alone cannot bound storage for empty continuation frames.
            public function newMessage(): MessageInterface
            {
                return new class extends Message {
                    public function addFrame(FrameInterface $fragment): MessageInterface
                    {
                        if (count($this) >= 32) { throw new \OverflowException('Too many fragments.'); }
                        return parent::addFrame($fragment);
                    }
                };
            }
        };
        $conn->on('data', function (string $data): void {
            try {
                $this->frames->onData($data);
            } catch (\Throwable) {
                $this->conn->close();
            }
        });
        $conn->on('drain', function (): void {
            $pending = $this->pending;
            $this->pending = '';
            $this->blocked = false;
            if ($pending !== '') { $this->write($pending); }
        });
    }

    private function incoming(): void
    {
        $second = intdiv(hrtime(true), 1000000000);
        if ($this->window !== $second) {
            $this->window = $second;
            $this->received = 0;
        }
        if (++$this->received > 32) { throw new \OverflowException('Message rate exceeded.'); }
        $this->missed = 0;
    }

    private function message(MessageInterface $message): void
    {
        $this->incoming();
        if ($message->isBinary()) { $this->conn->close(); return; }
        if (count($this->inbox) >= 128) { $this->conn->close(); return; }
        $this->inbox->enqueue([$this->id, $message->getPayload()]);
    }

    public function dispatch(#[\SensitiveParameter] string $json, \Closure $handler): void
    {
        if (!$this->conn->isWritable()) { return; }
        try {
            $request = json_decode($json, true, 24, JSON_THROW_ON_ERROR);
            if (!is_array($request) || !str_starts_with(ltrim($json), '{')) {
                throw new \UnexpectedValueException('Expected a JSON object.');
            }
            $this->send($handler($this->id, $request, $this->ip));
        } catch (\Throwable) {
            $this->conn->close();
        }
    }

    private function control(FrameInterface $frame): void
    {
        $this->incoming();
        if ($frame->getOpcode() === Frame::OP_CLOSE) {
            $this->conn->end($frame->getContents());
        } elseif ($frame->getOpcode() === Frame::OP_PING) {
            $this->write((new Frame($frame->getPayload(), true, Frame::OP_PONG))->getContents());
        }
    }

    public function heartbeat(): void
    {
        if (++$this->missed > 3 || !$this->conn->isWritable()) {
            $this->conn->close();
            return;
        }
        $this->write((new Frame('', true, Frame::OP_PING))->getContents());
    }

    public function send(array $event): void
    {
        $json = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false || strlen($json) > self::MAX_REPLY) {
            $this->conn->close();
            return;
        }
        $this->write((new Frame($json))->getContents());
    }

    private function write(string $data): void
    {
        if (!$this->conn->isWritable()) { return; }
        if (!$this->blocked) {
            $this->blocked = !$this->conn->write($data);
        } elseif (strlen($this->pending) + strlen($data) <= self::MAX_REPLY) {
            $this->pending .= $data;
        } else {
            $this->conn->close();
        }
    }
}
