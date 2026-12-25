<?php

declare(strict_types=1);

namespace Tomvondracek\ErrorAlerts\Tests\Docker;

use RuntimeException;

/**
 * The inbox of an account on the mail server, read over IMAP like an email client does.
 */
final readonly class Mailbox
{
    public function __construct(
        private string $user,
        private string $password,
    ) {
    }

    /**
     * Waits until there are as many emails: they are sent when the visitor has the page already.
     *
     * @return list<ReceivedEmail> all in the inbox, the oldest first
     */
    public function waitFor(int $count): array
    {
        $deadline = microtime(true) + 20;
        do {
            $numbers = $this->numbers();
            if (count($numbers) >= $count) {
                return array_map(fn (int $number): ReceivedEmail => ReceivedEmail::fromSource($this->request('/;MAILINDEX=' . $number)), $numbers);
            }

            usleep(200_000);
        } while (microtime(true) < $deadline);

        [, $log] = Compose::run('logs', '--tail', '20', 'php');

        throw new RuntimeException(sprintf('%d instead of %d email(s) in the inbox of %s. %s', count($numbers), $count, $this->user, $log));
    }

    /**
     * @return list<int>
     */
    private function numbers(): array
    {
        // Lines such as "* 2 EXISTS" follow when an email arrives at this moment.
        if (preg_match('~^\* SEARCH([ \d]*)~m', $this->request('', 'SEARCH ALL'), $matches) !== 1) {
            throw new RuntimeException('The mail server did not answer the search.');
        }

        preg_match_all('~\d+~', $matches[1], $numbers);

        return array_map(intval(...), $numbers[0]);
    }

    /**
     * @param non-empty-string|null $command instead of fetching the path
     */
    private function request(string $path, ?string $command = null): string
    {
        $curl = curl_init(sprintf('imap://%s/INBOX%s', Compose::address('mail', 3143), $path));
        curl_setopt_array($curl, [
            CURLOPT_USERPWD => $this->user . ':' . $this->password,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
        ]);
        if ($command !== null) {
            curl_setopt($curl, CURLOPT_CUSTOMREQUEST, $command);
        }

        $response = curl_exec($curl);

        return is_string($response) ? $response : throw new RuntimeException('IMAP: ' . curl_error($curl));
    }
}
