<?php

/*
 * This file is part of fof/upload.
 *
 * Copyright (c) FriendsOfFlarum.
 * Copyright (c) Flagrow.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Upload\Repositories;

use Carbon\Carbon;
use enshrined\svgSanitize\Sanitizer;
use Flarum\Foundation\Paths;
use Flarum\Foundation\ValidationException;
use Flarum\Http\UrlGenerator;
use Flarum\Post\Post;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use FoF\Upload\Adapters;
use FoF\Upload\Adapters\AwsS3;
use FoF\Upload\Adapters\Manager;
use FoF\Upload\Commands\Download as DownloadCommand;
use FoF\Upload\Contracts\UploadAdapter;
use FoF\Upload\Download;
use FoF\Upload\Driver\Config;
use FoF\Upload\Events\File\IsSlugged;
use FoF\Upload\Exceptions\InvalidUploadException;
use FoF\Upload\File;
use FoF\Upload\Mime\MimeTypeDetector;
use FoF\Upload\Relations\EmbeddedFiles;
use FoF\Upload\Validators\UploadValidator;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Str;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Psr\Http\Message\UploadedFileInterface;
use Ramsey\Uuid\Uuid;
use s9e\TextFormatter\Parser\AttributeFilters\UrlFilter;
use Symfony\Component\HttpFoundation\File\UploadedFile as Upload;
use Symfony\Contracts\Translation\TranslatorInterface;

class FileRepository
{
    /**
     * @var string
     */
    protected $path;

    /** @var string[]|null */
    protected ?array $storageBases = null;

    public function __construct(
        Paths $paths,
        private UploadValidator $validator,
        private SettingsRepositoryInterface $settings,
        private Dispatcher $events,
        private Sanitizer $sanitizer,
        private TranslatorInterface $translator,
        private Manager $manager,
        private UrlGenerator $url,
        private MimeTypeDetector $mimeTypeDetector,
        private Config $config
    ) {
        $this->path = $paths->storage;
    }

    public function query(): Builder
    {
        return File::query();
    }

    public function findByUuid(string $uuid): ?File
    {
        $file = File::byUuid($uuid)
            ->with('downloads')
            ->first();

        return $file instanceof File ? $file : null;
    }

    public function findByUrl(string $url): ?File
    {
        $file = File::byUrl($url)
            ->with('downloads')
            ->first();

        return $file instanceof File ? $file : null;
    }

    /**
     * The files content embeds as previews: those loaded with its post, or
     * else all of them in one query rather than one for each preview.
     *
     * @return Collection<int, File>
     */
    public function findEmbeddedIn(string $xml, mixed $context = null): Collection
    {
        if ($context instanceof Post && $context->relationLoaded(EmbeddedFiles::NAME)) {
            return $context->getRelation(EmbeddedFiles::NAME);
        }

        $references = EmbeddedFiles::referencesIn($xml);

        if (!$references['uuids'] && !$references['urls']) {
            return new Collection();
        }

        return EmbeddedFiles::constrain(File::query(), $references)->get();
    }

    public function createFileFromUpload(
        Upload $file,
        ?User $actor,
        string $mime,
        bool $hideFromMediaManager = false,
        bool $sharedFile = false
    ): File {
        // Generate a guaranteed unique Uuid.
        while ($uuid = Uuid::uuid4()->toString()) {
            if (!$this->findByUuid($uuid)) {
                break;
            }
        }

        $this->events->dispatch(
            $event = new IsSlugged($file, $actor, $mime, $this->getBasename($file, $uuid))
        );

        return (new File())->forceFill([
            'uuid'                    => $uuid,
            'base_name'               => $event->slug,
            'size'                    => $file->getSize(),
            'type'                    => $mime,
            'actor_id'                => $sharedFile ? null : ($actor ? $actor->id : null), // shared files are not associated with a user
            'hidden'                  => $hideFromMediaManager,
            'shared'                  => $sharedFile,
        ]);
    }

    public function moveUploadedFileToTemp(UploadedFileInterface $upload): ?Upload
    {
        $this->handleUploadError($upload->getError());

        // Move the file to a temporary location first.
        /**
         * sometimes function tempnam() maybe show notice
         * https://www.php.net/manual/zh/function.tempnam.php.
         *
         * Please note that this function might throw a notice in PHP 7.1.0 and above.
         * This was a bugfix: https://bugs.php.net/bug.php?id=69489
         * PHP Notice:tempnam(): file created in the system's temporary directory
         *
         * That Notice will lead to
         * Fatal error: Uncaught Laminas\HttpHandlerRunner\Exception\EmitterException:
         * Output has been emitted previously; cannot emit response
         */
        $tempFile = @tempnam($this->path.'/tmp', 'fof.upload.');
        $upload->moveTo($tempFile);

        $file = new Upload(
            $tempFile,
            $upload->getClientFilename(),
            $upload->getClientMediaType(),
            $upload->getError(),
            true
        );

        $this->validator->assertValid(compact('file'));

        return $file;
    }

    protected function handleUploadError(int $code): void
    {
        switch ($code) {
            case UPLOAD_ERR_INI_SIZE:
                throw new InvalidUploadException('max_upload_file_size_ini', 413);
            case UPLOAD_ERR_FORM_SIZE:
                throw new InvalidUploadException('max_upload_file_size_form', 413);
            case UPLOAD_ERR_PARTIAL:
                throw new InvalidUploadException('partial_upload', 206);
            case UPLOAD_ERR_NO_FILE:
                throw new InvalidUploadException('no_file_uploaded', 400);
            case UPLOAD_ERR_NO_TMP_DIR:
                throw new InvalidUploadException('no_upload_tmp_folder', 500);
            case UPLOAD_ERR_CANT_WRITE:
                throw new InvalidUploadException('cannot_write_to_disk', 500);
            case UPLOAD_ERR_EXTENSION:
                throw new InvalidUploadException('upload_blocked_by_php_extension', 500);
            case UPLOAD_ERR_OK:
                break;
        }
    }

    public function removeFromTemp(Upload $file): bool
    {
        $filesystem = $this->getTempFilesystem($file->getPath());
        if ($filesystem->fileExists($file->getBasename())) {
            $filesystem->delete($file->getBasename());

            return true;
        }

        return true;
    }

    protected function getTempFilesystem(string $path): Filesystem
    {
        return new Filesystem(new LocalFilesystemAdapter($path));
    }

    public function determineExtension(Upload $upload): string
    {
        $whitelistedClientExtensions = explode(',', $this->settings->get('fof-upload.whitelistedClientExtensions', ''));

        $originalClientExtension = $upload->getClientOriginalExtension();

        // Check the extension is not blank and is in the whitelist
        if ($originalClientExtension && in_array($originalClientExtension, $whitelistedClientExtensions)) {
            return $originalClientExtension;
        }

        return $this->mimeTypeDetector
            ->withUpload($upload)
            ->getFileExtension($whitelistedClientExtensions, $originalClientExtension);
    }

    protected function getBasename(Upload $upload, string $uuid): string
    {
        $name = pathinfo($upload->getClientOriginalName(), PATHINFO_FILENAME);

        $slug = trim(Str::slug($name));

        return sprintf(
            '%s.%s',
            empty($slug) ? $uuid : $slug,
            $this->determineExtension($upload)
        );
    }

    /**
     * @return resource|string
     */
    public function readUpload(Upload $upload, ?UploadAdapter $adapter = null)
    {
        $filesystem = $this->getTempFilesystem($upload->getPath());

        return $adapter?->supportsStreams()
            ? $filesystem->readStream($upload->getBasename())
            : $filesystem->read($upload->getBasename());
    }

    public function downloadedEntry(File $file, DownloadCommand $command): Download
    {
        $download = new Download();

        $download->forceFill([
            'file_id'       => $file->id,
            'discussion_id' => $command->discussionId,
            'post_id'       => $command->postId,
            'downloaded_at' => new Carbon(),
        ]);

        if (!$command->actor->isGuest()) {
            $download->actor_id = $command->actor->id;
        }

        $download->save();

        return $download;
    }

    private function fileMatchPattern(Connection $db, string $column): Expression
    {
        $value = "nullif({$db->getTablePrefix()}$column, '')";

        // Older SQLite lacks CONCAT(), and PostgreSQL's CONCAT() skips NULL values.
        return $db->raw(in_array($db->getDriverName(), ['sqlite', 'pgsql'], true)
            ? "'%' || $value || '%'"
            : "CONCAT('%', $value, '%')");
    }

    public function matchFilesForPost(Post $post): void
    {
        $table = (new File())->getTable();

        $db = (new File())->getConnection();

        File::query()
            // Files already mapped to the post.
            ->whereHas('posts', fn ($query) => $query->where('posts.id', $post->id))
            // Files found in (new) content — match by URL or UUID (some templates only embed the UUID).
            ->orWhereExists(
                fn ($query) => $query
                    ->select($db->raw(1))
                    ->from('posts')
                    ->where('posts.id', $post->id)
                    ->where(function ($q) use ($table, $db) {
                        $q->whereColumn('posts.content', 'like', $this->fileMatchPattern($db, "$table.url"))
                          ->orWhereColumn('posts.content', 'like', $this->fileMatchPattern($db, "$table.uuid"));
                    })
            )
            // Loop over every found item to de- or attach.
            ->each(function (File $file) use ($post) {
                if (Str::contains($post->content, $file->url) || Str::contains($post->content, $file->uuid)) {
                    $file->posts()->attach($post);
                } else {
                    $file->posts()->detach($post);
                }
            });
    }

    public function matchPosts(): int
    {
        $table = (new File())->getTable();
        $db = (new File())->getConnection();
        $prefix = $db->getTablePrefix();

        $changes = 0;

        // GROUP_CONCAT is MySQL/SQLite only; PostgreSQL uses STRING_AGG.
        $isPostgres = $db->getDriverName() === 'pgsql';
        $aggregateExpr = $isPostgres
            ? "string_agg(distinct cast({$prefix}posts.id as text), ',')"
            : "group_concat(distinct {$prefix}posts.id)";

        // Finds files and the posts they have been published in.
        File::query()
            // Sorting is required when using each, for bulk querying.
            ->orderBy("$table.id")
            // Load everything for files, and any matched post ids concatenated.
            ->select("$table.*", $db->raw("$aggregateExpr as matched_post_ids"))
            // Join on the posts table so that we can find posts that contain the file url or uuid.
            // Some templates (e.g. FileTemplate) only embed the uuid in post content, not the url.
            ->leftJoin('posts', function (JoinClause $join) use ($table, $db) {
                $join
                    ->on("$table.actor_id", '=', 'posts.user_id')
                    ->where(function ($q) use ($table, $db) {
                        $q->where('posts.content', 'like', $this->fileMatchPattern($db, "$table.url"))
                          ->orWhere('posts.content', 'like', $this->fileMatchPattern($db, "$table.uuid"));
                    });
            })
            // Group the results by file id, this works together with the group_concat in the select.
            ->groupBy("$table.id")
            // Now loop over all discovered files.
            ->each(function (File $file) use (&$changes) {
                // Only ever adds: links are made when a post is saved — to any
                // author's post — and those must survive a remap, or --cleanup
                // deletes files that posts still show.
                $attached = $file->posts()->syncWithoutDetaching(
                    array_filter(explode(',', $file->matched_post_ids ?? ''))
                );

                $changes += count($attached['attached']);
            });

        // The join above only finds posts by the file's uploader — cheap, but it
        // misses a file used in someone else's post, and every file whose
        // uploader was deleted (core nulls their posts' user_id). Files still
        // without a post are looked for in every post.
        // By id, not offset: linking a file takes it out of this set as we go.
        File::query()
            ->whereDoesntHave('posts')
            ->where('shared', false)
            ->eachById(function (File $file) use (&$changes) {
                $changes += count($file->posts()->syncWithoutDetaching($this->postsUsing($file))['attached']);
            });

        return $changes;
    }

    /**
     * Ids of every post whose content has the file's uuid or URL, whoever
     * wrote it. A wildcard character in a URL can only widen the match, which
     * errs towards keeping a file.
     *
     * @return list<int>
     */
    public function postsUsing(File $file): array
    {
        $identifiers = $this->contentIdentifiers($file);

        if (!$identifiers) {
            return [];
        }

        return Post::query()
            ->where(function (Builder $query) use ($identifiers) {
                foreach ($identifiers as $identifier) {
                    $query->orWhere('content', 'like', '%'.$identifier.'%');
                }
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Whether a private message of flarum/messages has the file's uuid or URL.
     * A hidden message counts too, as it can be restored.
     */
    protected function usedInMessages(File $file): bool
    {
        $identifiers = $this->contentIdentifiers($file);

        return $identifiers && $file->getConnection()
            ->table('dialog_messages')
            ->where(function (QueryBuilder $query) use ($identifiers) {
                foreach ($identifiers as $identifier) {
                    $query->orWhere('content', 'like', '%'.$identifier.'%');
                }
            })
            ->exists();
    }

    /**
     * What a post or message that uses the file has in its content.
     *
     * @return array<string>
     */
    private function contentIdentifiers(File $file): array
    {
        return array_filter([$file->uuid, $file->url], fn (?string $value) => $value !== null && $value !== '');
    }

    public function cleanUp(Carbon $before, ?callable $confirm = null): int
    {
        /** @var Manager $manager */
        $manager = resolve(Manager::class);

        $count = 0;

        // Not whether flarum/messages is enabled: its messages stay while it's off.
        $hasMessages = (new File())->getConnection()->getSchemaBuilder()->hasTable('dialog_messages');

        File::query()
            ->whereDoesntHave('posts')
            ->where('shared', false)
            ->where('created_at', '<', $before)
            // By id, not offset: deleting or linking a file takes it out of this set.
            ->eachById(function (File $file) use ($manager, &$count, $confirm, $hasMessages) {
                try {
                    $adapter = $manager->instantiate($file->upload_method);
                } catch (ValidationException $e) {
                    return;
                }

                // Last check, so cleanup is safe without --map first: a file
                // any post still shows is linked to it and kept.
                if ($posts = $this->postsUsing($file)) {
                    $file->posts()->syncWithoutDetaching($posts);

                    return;
                }

                if ($hasMessages && $this->usedInMessages($file)) {
                    return;
                }

                // Legacy URLs can be rewritten by the formatter, so a missing match is inconclusive without a UUID.
                if (in_array($file->uuid, [null, ''], true)) {
                    return;
                }

                if ($confirm !== null && $confirm($file, $adapter) !== true) {
                    return;
                }

                if ($this->deleteFromStorage($file, $adapter)) {
                    $file->delete() && $count++;
                }
            });

        return $count;
    }

    /**
     * Remove a file's stored objects — its thumbnail, then the file itself.
     *
     * The thumbnail goes first, and deleting an object that is already gone
     * succeeds on every Flysystem adapter, so after a partial failure the caller
     * keeps the row and a retry finishes the job.
     */
    public function deleteFromStorage(File $file, UploadAdapter $adapter): bool
    {
        if ($file->thumbnail_path) {
            $thumbnail = clone $file;
            $thumbnail->path = $file->thumbnail_path;

            if ($adapter->delete($thumbnail) === false) {
                return false;
            }
        }

        return $adapter->delete($file) !== false;
    }

    /**
     * If an SVG has been uploaded, remove any unwanted tags & attrs, if possible.
     *
     *
     * @param Upload $file
     * @param string $mime
     *
     * @throws ValidationException
     *
     * @return void
     */
    public function sanitizeSvg(Upload $file, string $mime): void
    {
        if (!Str::startsWith($mime, 'image/svg')) {
            return;
        }

        $cleanSvg = $this->sanitizer->sanitize(file_get_contents($file->getPathname()));

        /** @phpstan-ignore-next-line */
        if (!$cleanSvg || $cleanSvg === false) {
            //TODO maybe expose the error list via ValidationException?
            //$issues = $this->sanitizer->getXmlIssues();
            throw new ValidationException(['upload' => $this->translator->trans('fof-upload.api.upload_errors.svg_failure')]);
        }

        file_put_contents($file->getPathname(), $cleanSvg, LOCK_EX);
    }

    /**
     * Determine the mime type of an uploaded file.
     *
     *
     * @param Upload $file
     *
     * @throws ValidationException
     *
     * @return string|null
     */
    public function determineMime(Upload $file): ?string
    {
        return $this->mimeTypeDetector
            ->forFile($file->getPathname())
            ->getMimeType();
    }

    public function generateFilenameFor(File $file, bool $withFolder = false): string
    {
        $today = (new Carbon());

        $path = $today->timestamp.'-'.$today->micro.'-'.$file->base_name;

        return $withFolder ? sprintf(
            '%s%s%s',
            $today->toDateString(),
            '/',
            $path
        ) : $path;
    }

    /**
     * Determine the hostname for the adapter used for this file.
     *
     * Currently only available for AwsS3.
     *
     * @param File $file
     *
     * @returns string|null
     */
    public function getHostnameForFile(File $file, UploadAdapter $adapter): ?string
    {
        if ($adapter instanceof AwsS3) {
            return $adapter->hostName();
        } elseif ($adapter instanceof Adapters\Local) {
            // Uploads made while a CDN is set were given its URL, so build the same one.
            if ($cdnUrl = $this->config->getLocalCdnUrl()) {
                return rtrim($cdnUrl, '/').'/assets/files';
            }

            return $this->url->to('forum')->path('assets/files');
        }

        return null;
    }

    /**
     * Build and return the absolute URL for a file.
     *
     * @param File $file
     *
     * @returns string|null
     */
    public function getUrlForFile(File $file): ?string
    {
        return $this->storageUrlFor($file, $file->path);
    }

    /**
     * Build and return the absolute URL for a file's thumbnail, using the live
     * hostname so that CDN domain changes are reflected automatically.
     *
     * Returns null when the file has no thumbnail or the adapter does not support
     * dynamic URL generation (e.g. Imgur).
     *
     * @param File $file
     *
     * @returns string|null
     */
    public function getThumbnailUrlForFile(File $file): ?string
    {
        return $this->storageUrlFor($file, $file->thumbnail_path);
    }

    /**
     * The URL to render for a file embedded in a post, in the form the parser
     * stores posted URLs.
     */
    public function getEmbedUrlForFile(File $file): string
    {
        return $this->asPosted($this->getUrlForFile($file) ?: $file->url);
    }

    /**
     * The URL to render for an embedded file's thumbnail, in the form the
     * parser stores posted URLs.
     */
    public function getEmbedThumbnailUrlForFile(File $file): ?string
    {
        $url = $this->getThumbnailUrlForFile($file);

        return $url ? $this->asPosted($url) : null;
    }

    protected function storageUrlFor(File $file, ?string $path): ?string
    {
        if (!$path || !$file->upload_method) {
            return null;
        }

        try {
            $adapter = $this->manager->forUrls($file->upload_method);

            if (!in_array(get_class($adapter), [Adapters\Local::class, Adapters\AwsS3::class])) {
                return null;
            }

            $host = $this->getHostnameForFile($file, $adapter);
        } catch (ValidationException|\InvalidArgumentException|\RuntimeException $e) {
            // Not set up (any more), e.g. S3 with its settings removed.
            return null;
        }

        return rtrim($host, '/').'/'.$path;
    }

    /**
     * The URL a text preview reads from the browser. That only works on the
     * forum's own host, so a local file comes from there even behind a CDN.
     */
    public function getTextPreviewUrlForFile(File $file): string
    {
        if ($file->upload_method === 'local') {
            return $this->asPosted($this->url->to('forum')->path('assets/files').'/'.$file->path);
        }

        return $this->getEmbedUrlForFile($file);
    }

    /**
     * A URL as the parser stores posted ones: the host normalised and the rest
     * percent-encoded, so it's safe in the templates' CSS and script too.
     */
    protected function asPosted(string $url): string
    {
        return UrlFilter::filter($url, ['allowedSchemes' => '/^https?$/i']) ?: '';
    }

    /**
     * Whether a URL points into the forum's own upload storage: the local
     * files directory (on the forum or its CDN), or the S3 bucket or CDN when
     * that adapter is set up.
     */
    public function isOnStorage(string $url): bool
    {
        foreach ($this->storageBases() as $base) {
            if (str_starts_with($url, $base.'/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Kept for this instance: building the S3 adapter can mean reading AWS config files.
     *
     * @return string[]
     */
    protected function storageBases(): array
    {
        if ($this->storageBases !== null) {
            return $this->storageBases;
        }

        $bases = [$this->url->to('forum')->path('assets/files')];

        if ($cdnUrl = $this->config->getLocalCdnUrl()) {
            $bases[] = rtrim($cdnUrl, '/').'/assets/files';
        }

        try {
            $s3 = $this->manager->forUrls('aws-s3');

            if ($s3 instanceof AwsS3) {
                $bases[] = $s3->hostName();
            }
        } catch (\Throwable) {
            // S3 is not set up on this forum.
        }

        return $this->storageBases = array_values(array_filter(array_map(fn ($base) => rtrim($this->asPosted(rtrim((string) $base, '/')), '/'), $bases)));
    }
}
