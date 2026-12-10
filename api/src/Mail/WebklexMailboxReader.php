<?php

namespace App\Mail;

use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\Message;

/** Lecture IMAP via webklex/php-imap (PHP pur, sans l'extension imap retirée du noyau). */
final class WebklexMailboxReader implements MailboxReader, MailboxAppender, MailboxMover, MailboxFolders, MailboxDraftReader, MailboxFlags
{
    private ?\Webklex\PHPIMAP\Client $client = null;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $user,
        #[\SensitiveParameter] private readonly string $password,
        private readonly string $encryption = 'none',
        private readonly bool $validateCert = true,
    ) {
    }

    /**
     * Test de connexion : se connecter, s'identifier, ouvrir la boîte de réception en lecture seule (EXAMINE). Rien de plus : pas de recherche
     * par UID, qu'un serveur strict refuse quand le numéro dépasse 32 bits.
     *
     * @throws ImapProbeFailed avec l'étape en cause
     */
    public function probe(): void
    {
        try {
            $client = $this->client();
        } catch (\Throwable $e) {
            throw ImapProbeFailed::fromConnect($e);
        }
        try {
            $client->checkFolder('INBOX');
        } catch (\Throwable $e) {
            throw new ImapProbeFailed('inbox', $e);
        }
    }

    public function fetchAfter(string $folder, int $afterUid): array
    {
        $client = $this->client();
        $box = $client->getFolderByPath($folder);
        if ($box === null) {
            return [];
        }
        // « UID n+1:* » renvoie toujours le dernier message même s'il est plus ancien : on refiltre.
        $messages = $box->messages()->whereUid(($afterUid + 1).':*')->leaveUnread()->setFetchBody(false)->get();

        $out = [];
        foreach ($messages as $m) {
            if ((int) $m->getUid() > $afterUid) {
                $out[] = $this->toHeader($m, $folder);
            }
        }
        usort($out, static fn (MailHeader $a, MailHeader $b) => $a->uid <=> $b->uid);

        return $out;
    }

    public function folders(): array
    {
        $out = [];
        foreach ($this->client()->getFolders(false, null, true) as $f) {
            if ($f->no_select) {
                continue;
            }
            $out[] = ['path' => $f->full_name, 'name' => $f->name, 'delimiter' => $f->delimiter];
        }

        return $out;
    }

    public function createFolder(string $path): void
    {
        $this->client()->createFolder($path, false);
    }

    public function renameFolder(string $from, string $to): void
    {
        ($this->client()->getFolderByPath($from) ?? throw new \RuntimeException("Dossier $from introuvable."))->rename($to, false);
    }

    public function deleteFolder(string $path): void
    {
        $this->client()->deleteFolder($path, false);
    }

    public function countMessages(string $path): int
    {
        $box = $this->client()->getFolderByPath($path) ?? throw new \RuntimeException("Dossier $path introuvable.");
        $status = $box->status();

        return (int) ($status['exists'] ?? $box->messages()->all()->leaveUnread()->setFetchBody(false)->count());
    }

    public function fetchRecent(string $folder, int $limit): array
    {
        $box = $this->client()->getFolderByPath($folder);
        if ($box === null) {
            return [];
        }
        $messages = $box->messages()->all()->leaveUnread()->setFetchBody(false)->setFetchOrderDesc()->limit($limit, 1)->get();
        $out = [];
        foreach ($messages as $m) {
            $out[] = $this->toHeader($m, $folder);
        }
        usort($out, static fn (MailHeader $a, MailHeader $b) => $a->uid <=> $b->uid);

        return $out;
    }

    public function uids(string $folder): array
    {
        $box = $this->client()->getFolderByPath($folder) ?? throw new \RuntimeException("Dossier $folder introuvable.");

        return array_values(array_map(intval(...), $box->messages()->all()->search()->all()));
    }

    public function unseenUids(string $folder): array
    {
        $box = $this->client()->getFolderByPath($folder) ?? throw new \RuntimeException("Dossier $folder introuvable.");

        return array_values(array_map(intval(...), $box->messages()->whereUnseen()->search()->all()));
    }

    public function setSeen(string $folder, int $uid, bool $seen): void
    {
        $m = $this->client()->getFolderByPath($folder)?->messages()->whereUid((string) $uid)->leaveUnread()->setFetchBody(false)->get()->first()
            ?? throw new \RuntimeException('Message introuvable sur le serveur.');
        $seen ? $m->setFlag('Seen') : $m->unsetFlag('Seen');
    }

    public function append(string $folder, string $rawMessage, array $flags = ['\\Seen']): void
    {
        $box = $this->client()->getFolderByPath($folder) ?? $this->client()->createFolder($folder, false);
        $box->appendMessage($rawMessage, $flags);
    }

    public function move(string $folder, int $uid, string $messageId, string $target): ?int
    {
        $client = $this->client();
        $from = $client->getFolderByPath($folder) ?? throw new \RuntimeException("Dossier $folder introuvable.");
        $dest = $client->getFolderByPath($target) ?? $client->createFolder($target, false);
        $m = $from->messages()->whereUid((string) $uid)->leaveUnread()->setFetchBody(false)->get()->first() ?? throw new \RuntimeException('Message introuvable sur le serveur.');
        $m->move($dest->path, true, true);
        $dest = $client->getFolderByPath($target) ?? $dest;
        $moved = $dest->messages()->whereMessageId($messageId)->leaveUnread()->setFetchBody(false)->get()->first();

        return $moved === null ? null : (int) $moved->getUid();
    }

    public function invitation(string $folder, int $uid): ?string
    {
        foreach ($this->message($folder, $uid)?->getAttachments() ?? [] as $a) {
            if (str_contains(strtolower((string) $a->getMimeType()), 'calendar') || str_ends_with(strtolower((string) $a->getName()), '.ics')) {
                $c = (string) $a->getContent();

                return $c !== '' && \strlen($c) <= 200_000 ? $c : null;
            }
        }

        return null;
    }

    public function attachments(string $folder, int $uid): array
    {
        $out = [];
        foreach ($this->message($folder, $uid)?->getAttachments() ?? [] as $a) {
            $out[] = ['name' => MimeDecoder::decode((string) $a->getName()) ?: 'pièce-jointe', 'size' => (int) $a->getSize(), 'type' => (string) $a->getMimeType()];
        }

        return $out;
    }

    public function attachment(string $folder, int $uid, int $index): ?array
    {
        $list = array_values(iterator_to_array($this->message($folder, $uid)?->getAttachments() ?? [], false));
        $a = $list[$index] ?? null;

        return $a === null ? null : ['name' => MimeDecoder::decode((string) $a->getName()) ?: 'pièce-jointe', 'type' => (string) $a->getMimeType(), 'content' => (string) $a->getContent()];
    }

    private function message(string $folder, int $uid): ?Message
    {
        return $this->client()->getFolderByPath($folder)?->messages()->whereUid((string) $uid)->leaveUnread()->setFetchBody(true)->get()->first();
    }

    public function draftRecipients(string $folder, int $uid): array
    {
        $m = $this->client()->getFolderByPath($folder)?->messages()->whereUid((string) $uid)->leaveUnread()->setFetchBody(false)->get()->first();
        $list = static function ($attr): array {
            $out = [];
            foreach ($attr?->all() ?? [] as $a) {
                $address = strtolower(trim((string) ($a->mail ?? '')));
                if ($address !== '' && filter_var($address, \FILTER_VALIDATE_EMAIL)) {
                    $out[] = $address;
                }
            }

            return array_values(array_unique($out));
        };

        return ['cc' => $m === null ? [] : $list($m->getCc()), 'bcc' => $m === null ? [] : $list($m->getBcc())];
    }

    public function fetchBody(string $folder, int $uid): ?string
    {
        $text = $this->fetchContent($folder, $uid)?->text;

        return $text === null || $text === '' ? null : $text;
    }

    public function fetchContent(string $folder, int $uid): ?MailContent
    {
        $m = $this->message($folder, $uid);
        if ($m === null) {
            return null;
        }
        $html = trim((string) $m->getHTMLBody());
        $text = trim((string) $m->getTextBody());
        if ($text === '') {
            $text = trim(html_entity_decode(strip_tags((string) preg_replace('#<(script|style)\b.*?</\1>#is', '', $html)), ENT_QUOTES | ENT_HTML5));
        }
        if ($text === '' && $html === '') {
            return null;
        }
        $inline = [];
        if (stripos($html, 'cid:') !== false) {
            foreach ($m->getAttachments() as $a) {
                $id = trim((string) $a->getId(), '<> ');
                if ($id !== '' && str_starts_with(strtolower((string) $a->getMimeType()), 'image/')) {
                    $inline[$id] = ['type' => (string) $a->getMimeType(), 'content' => (string) $a->getContent()];
                }
            }
        }

        return new MailContent($text, $html === '' ? null : $html, $inline);
    }

    private function client(): \Webklex\PHPIMAP\Client
    {
        if ($this->client === null) {
            $c = (new ClientManager())->make([
                'host' => $this->host,
                'port' => $this->port,
                // « tls » est le STARTTLS de l'interface (port 143) ; pour webklex, « tls » serait du chiffrement d'emblée, refusé sur 143.
                'encryption' => match ($this->encryption) { 'none' => false, 'tls' => 'starttls', default => $this->encryption },
                'validate_cert' => $this->validateCert,
                'username' => $this->user,
                'password' => $this->password,
                'protocol' => 'imap',
            ]);
            $c->connect();
            $this->client = $c;
        }

        return $this->client;
    }

    private function toHeader(Message $m, string $folder): MailHeader
    {
        $from = $m->getFrom()->first();
        $to = [];
        foreach ([$m->getTo(), $m->getCc()] as $attr) {
            foreach ($attr->all() as $t) {
                $to[] = strtolower((string) ($t->mail ?? ''));
            }
        }
        $date = $m->getDate()->first();
        $raw = $m->getHeader()->raw ?? '';

        return new MailHeader(
            messageId: (string) $m->getMessageId(),
            inReplyTo: ($v = trim((string) $m->getInReplyTo())) !== '' ? $v : null,
            references: preg_split('/\s+/', trim((string) $m->getReferences()), -1, PREG_SPLIT_NO_EMPTY) ?: [],
            fromName: MimeDecoder::decode((string) ($from->personal ?? '')),
            fromAddress: (string) ($from->mail ?? ''),
            to: $to,
            subject: MimeDecoder::decode((string) $m->getSubject()),
            date: $date instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($date) : new \DateTimeImmutable(),
            autoSubmitted: ReplyDetector::looksAutomatic(
                self::rawHeader($raw, 'Auto-Submitted'),
                self::rawHeader($raw, 'Precedence'),
                self::rawHeader($raw, 'X-Auto-Response-Suppress'),
            ),
            uid: (int) $m->getUid(),
            folder: $folder,
            seen: $m->hasFlag('seen'),
        );
    }

    private static function rawHeader(string $raw, string $name): ?string
    {
        return preg_match('/^'.preg_quote($name, '/').':[ \t]*(.*)$/mi', $raw, $mm) === 1 ? trim($mm[1]) : null;
    }
}
