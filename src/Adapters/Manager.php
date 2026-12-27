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

namespace FoF\Upload\Adapters;

use Aws\CommandInterface;
use Aws\S3\S3Client;
use Flarum\Foundation\Paths;
use Flarum\Foundation\ValidationException;
use Flarum\Http\UrlGenerator;
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\Upload\Adapters;
use FoF\Upload\Contracts\UploadAdapter;
use FoF\Upload\Driver\Config;
use FoF\Upload\Events\Adapter\Collecting;
use FoF\Upload\Events\Adapter\Instantiate;
use FoF\Upload\Helpers\Util;
use GuzzleHttp\Client as Guzzle;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnixVisibility\PortableVisibilityConverter;
use League\Flysystem\Visibility;
use Overtrue\Flysystem\Qiniu\QiniuAdapter;
use Psr\Http\Message\RequestInterface;
use Qiniu\Http\Client as QiniuClient;

class Manager
{
    /**
     * @var array<string, UploadAdapter> adapters kept for building URLs
     */
    protected array $urlAdapters = [];

    public function __construct(
        protected Dispatcher $events,
        protected Paths $paths,
        protected Util $util,
        protected SettingsRepositoryInterface $settings,
        protected UrlGenerator $url,
        protected Config $config
    ) {
    }

    public function adapters(): Collection
    {
        $adapters = Collection::make([
            'aws-s3' => class_exists(S3Client::class),
            // Deprecated: Imgur no longer issues API client IDs, so only a forum that
            // already has one can use it. To be removed in the next major version.
            'imgur'  => (bool) $this->settings->get('fof-upload.imgurClientId'),
            'qiniu'  => class_exists(QiniuClient::class),
            'local'  => true,
        ]);

        $this->events->dispatch(new Collecting($adapters));

        return $adapters;
    }

    /**
     * An adapter to build file URLs with, kept for the request. Building one —
     * an S3Client, for S3 — for every image on a page is wasted work, and URL
     * building leaves no state on it. Anything that writes or deletes needs a
     * fresh one from instantiate(). Queue workers are restarted by core when
     * settings are saved, so a kept adapter never outlives its configuration.
     */
    public function forUrls(string $adapter): UploadAdapter
    {
        return $this->urlAdapters[$adapter] ??= $this->instantiate($adapter);
    }

    public function instantiate(string $adapter): UploadAdapter
    {
        // Normalize legacy adapter names (awss3 from class name, DB migration)
        $adapter = $adapter === 'awss3' ? 'aws-s3' : $adapter;

        $adapters = $this->adapters()
            // Drops adapters that cannot be instantiated due to missing packages.
            ->filter(function ($available) {
                return $available;
            });

        $configured = $adapters->get($adapter);

        if (!$configured) {
            throw new ValidationException(['upload' => "No adapter configured for $adapter"]);
        }

        $method = Str::camel($adapter);

        $driver = $this->events->until(new Instantiate($adapter, $this->util));

        if (!$driver && !method_exists($this, $method)) {
            throw new ValidationException(['upload' => "Cannot instantiate adapter $adapter"]);
        }

        $instance = $driver ?? $this->{$method}($this->util);

        if ($instance === null) {
            throw new ValidationException(['upload' => "Cannot instantiate adapter $adapter"]);
        }

        // Stamp the canonical registration key so Util::setMethod() can store it
        // in File::upload_method without deriving it from the class name.
        // This is the only place where the registered key ($adapter) is known.
        if (property_exists($instance, 'adapterKey')) {
            $instance->adapterKey = $adapter;
        }

        return $instance;
    }

    /**
     * @param Util $util
     *
     * @return Adapters\AwsS3|null
     */
    protected function awsS3(Util $util)
    {
        $config = $this->config->getS3Config();

        // Without a bucket setting the adapter can't be built: S3 isn't set up.
        if (!is_string($config['bucket'])) {
            return null;
        }

        $s3Config = [
            'region'                  => $config['region'],
            'version'                 => 'latest',
            'endpoint'                => $config['endpoint'],
            'use_path_style_endpoint' => $config['use_path_style_endpoint'],
        ];

        // Only explicitly provide credentials if available.
        // Otherwise S3Client will attempt to use instance profile.
        if (isset($config['credentials'])) {
            $s3Config['credentials'] = $config['credentials'];
        }

        $client = new S3Client($s3Config);

        // Flysystem sends the "private" ACL when it isn't given one, and a bucket
        // with ACLs disabled (the AWS default) rejects any upload that sends it.
        if (empty($config['acl'])) {
            $client->getHandlerList()->appendInit(
                fn (callable $handler) => function (CommandInterface $command, ?RequestInterface $request = null) use ($handler) {
                    unset($command['ACL']);

                    return $handler($command, $request);
                },
                'fof-upload.no-acl'
            );
        }

        $leagueAdapter = new AwsS3V3Adapter(
            $client,
            $config['bucket'],
            $config['prefix'] ?? ''
        );

        return new Adapters\AwsS3(
            $leagueAdapter,
            $this->settings,
            $this->url,
            $this->config,
            $config['bucket'],
            $config['region'] ?? null,
            $config['prefix'] ?? ''
        );
    }

    /**
     * @param Util $util
     *
     * @return Adapters\Imgur|null
     */
    protected function imgur(Util $util)
    {
        if (!$this->settings->get('fof-upload.imgurClientId')) {
            return null;
        }

        return new Adapters\Imgur(
            new Guzzle([
                'base_uri' => 'https://api.imgur.com/3/',
                'headers'  => [
                    'Authorization' => 'Client-ID '.$this->settings->get('fof-upload.imgurClientId'),
                ],
            ])
        );
    }

    /**
     * @param Util $util
     *
     * @return Adapters\Local
     */
    protected function local(Util $util)
    {
        return new Adapters\Local(
            new LocalFilesystemAdapter(
                $this->paths->public.'/assets/files',
                PortableVisibilityConverter::fromArray([], Visibility::PUBLIC)
            ),
            $this->settings,
            $this->url,
            $this->config
        );
    }

    /**
     * @param Util $util
     *
     * @return Adapters\Qiniu|null
     */
    protected function qiniu(Util $util)
    {
        if (!$this->settings->get('fof-upload.qiniuKey')) {
            return null;
        }

        $client = new QiniuAdapter(
            $this->settings->get('fof-upload.qiniuKey'),
            $this->settings->get('fof-upload.qiniuSecret'),
            $this->settings->get('fof-upload.qiniuBucket'),
            $this->settings->get('fof-upload.cdnUrl')
        );

        return new Adapters\Qiniu($client, $this->settings, $this->url);
    }
}
