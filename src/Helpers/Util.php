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

namespace FoF\Upload\Helpers;

use Flarum\Foundation\ValidationException;
use Flarum\Http\UrlGenerator;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use FoF\Upload\Adapters\Flysystem;
use FoF\Upload\Adapters\Manager;
use FoF\Upload\Commands\Download;
use FoF\Upload\Contracts\Template;
use FoF\Upload\Contracts\UploadAdapter;
use FoF\Upload\File;
use FoF\Upload\Processors\ImageProcessor;
use FoF\Upload\Repositories\FileRepository;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Filesystem\Cloud;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laminas\Diactoros\Response\TextResponse;
use League\Flysystem\FilesystemException;
use Symfony\Contracts\Translation\TranslatorInterface;

class Util
{
    const DEFAULT_MAX_FILE_SIZE = 2048;
    const DEFAULT_MAX_IMAGE_WIDTH = 100;
    const DEFAULT_MAX_IMAGE_MEGAPIXELS = 64;

    const MIME_PERMISSION_PREFIX = 'fof-upload.upload-mime.';

    /**
     * The templates used to render files.
     *
     * @var array
     */
    protected $renderTemplates = [];

    /**
     * @return Collection
     */
    public function getAvailableUploadMethods()
    {
        return resolve(Manager::class)->adapters()
            ->filter(function ($available) {
                return $available;
            })
            ->map(function ($available, $item) {
                return resolve(TranslatorInterface::class)->trans('fof-upload.admin.upload_methods.'.$item);
            });
    }

    /**
     * @param string|null $json
     * @param mixed       $default
     * @param string|null $attribute
     *
     * @return mixed
     */
    public function getJsonValue($json, $default = null, $attribute = null)
    {
        if (empty($json)) {
            return $default;
        }

        $decoded = json_decode($json, true);
        $collect = collect(is_array($decoded) ? $decoded : []);

        if ($attribute) {
            return $collect->get($attribute, $default);
        }

        return $collect;
    }

    /**
     * @return Collection
     */
    public function getMimeTypesConfiguration()
    {
        $mimeTypes = resolve(SettingsRepositoryInterface::class)->get('fof-upload.mimeTypes');

        $config = $this->getJsonValue(
            $mimeTypes,
            $this->defaultMimeTypes()
        )->filter();

        if ($config->isEmpty()) {
            return $this->defaultMimeTypes();
        }

        // An empty pattern would match every file.
        return $config->reject(fn ($_, $pattern) => trim((string) $pattern) === '');
    }

    public function defaultMimeTypes(): Collection
    {
        $adapters = $this->getAvailableUploadMethods();

        return collect([
            '^image\/(jpeg|png|apng|gif|webp|avif|bmp|tiff|svg\+xml)$' => [
                'adapter'  => $adapters->flip()->last(),
                'template' => 'image-preview',
            ],
        ]);
    }

    /**
     * @param Template $template
     */
    public function addRenderTemplate(Template $template): void
    {
        $this->renderTemplates[$template->tag()] = $template;
    }

    /**
     * @return Template[]
     */
    public function getRenderTemplates()
    {
        return $this->renderTemplates;
    }

    /**
     * @param Template[] $templates
     */
    public function setRenderTemplates(array $templates): void
    {
        $this->renderTemplates = $templates;
    }

    /**
     * @return Collection
     */
    public function getAvailableTemplates()
    {
        $collect = [];

        /**
         * @var Template $template
         */
        foreach ($this->renderTemplates as $tag => $template) {
            $collect[$tag] = [
                'name'        => $template->name(),
                'description' => $template->description(),
            ];
        }

        return collect($collect);
    }

    /**
     * @param string|Template|null $template
     *
     * @return Template|array|null
     */
    public function getTemplate($template)
    {
        return Arr::get($this->renderTemplates, $template);
    }

    /**
     * @param File $file
     *
     * @return string|null
     */
    public function getBbcodeForFile(File $file): ?string
    {
        $template = $this->getTemplate($file->tag);

        if (is_array($template)) {
            return null;
        }

        return $template ? $template->preview($file) : null;
    }

    /**
     * The permissions to show in the grid. `from` is the slug of the one the file type had before, if it was given another.
     *
     * @return Collection<int, array{label: string, slug: string, from: string|null}>
     */
    public function getMimePermissions(): Collection
    {
        return $this->getMimeTypesConfiguration()
            ->filter(fn ($config) => trim((string) Arr::get($config, 'permission_label')) !== '')
            ->map(fn ($config) => [
                'label' => (string) Arr::get($config, 'permission_label'),
                'slug'  => (string) Arr::get($config, 'permission_slug'),
                'from'  => is_string($from = Arr::get($config, 'permission_from')) ? $from : null,
            ])
            ->values();
    }

    /**
     * The permission a file type needs besides the one to upload, if it has one.
     */
    public function getPermissionForMimeConfiguration(mixed $config): ?string
    {
        $label = trim((string) Arr::get($config, 'permission_label'));
        $slug = (string) Arr::get($config, 'permission_slug');

        return $label === '' && $slug === '' ? null : self::MIME_PERMISSION_PREFIX.$slug;
    }

    public function isPrivateShared(File $model): bool
    {
        return $model->shared && $model->hidden;
    }

    public function getAdapterForFile(File $file): ?UploadAdapter
    {
        if ($this->isPrivateShared($file)) {
            throw new ValidationException(['shared-file' => 'Private shared files are handled differently, not by an adapter.']);
        }

        return $this->getAdapterForMime($file->type);
    }

    /**
     * Resolve the adapter a file is actually stored on.
     *
     * Not the same thing as getAdapterForFile(), which maps the file's mime type
     * through the *current* configuration. That only agrees with reality while
     * the mapping is unchanged: remap a mime type, or delete the rule that
     * covered it, and existing files still live wherever they were originally
     * uploaded. Acting on the wrong adapter leaves the stored object behind —
     * and for a mime type no longer covered by any rule there is no adapter to
     * resolve at all.
     *
     * File::upload_method records where the file went, which is why cleanUp()
     * and getUrlForFile() both use it. Falls back to the mime mapping only for
     * legacy rows written before that column was populated.
     */
    public function getStorageAdapterForFile(File $file): ?UploadAdapter
    {
        if ($this->isPrivateShared($file)) {
            throw new ValidationException(['shared-file' => 'Private shared files are handled differently, not by an adapter.']);
        }

        if ($file->upload_method) {
            try {
                return resolve(Manager::class)->instantiate($file->upload_method);
            } catch (ValidationException $e) {
                // The adapter it was uploaded with is no longer available — its
                // package may have been removed. Fall through to the mime
                // mapping rather than failing outright, so a delete can still
                // clean up when the two happen to agree.
            }
        }

        return $this->getAdapterForMime($file->type);
    }

    public function getAdapterForMime(?string $mime): ?UploadAdapter
    {
        return $this->getAdapter(
            Arr::get($this->getMimeConfiguration($mime), 'adapter')
        );
    }

    /**
     * @param $mime
     *
     * @return mixed
     */
    public function getMimeConfiguration(?string $mime)
    {
        return $this->getMimeTypesConfiguration()->first(function ($_, $regex) use ($mime) {
            return preg_match("/$regex/", $mime);
        });
    }

    /**
     * @param ?string $adapter
     *
     * @return UploadAdapter|null
     */
    public function getAdapter(?string $adapter)
    {
        if (!$adapter) {
            return null;
        }

        /** @var Manager $manager */
        $manager = resolve(Manager::class);

        return $manager->instantiate($adapter);
    }

    public function moveFileToPublic(File $file): File
    {
        $privatePath = $file->path;
        $contents = $this->getPrivateDir()->get($privatePath);

        $adapter = $this->getAdapterForMime($file->type);

        if ($adapter === null || $contents === null) {
            throw new ValidationException(['file' => 'Could not move the file to public storage.']);
        }

        // Cleared first, so a thumbnail left behind by an earlier hide is never
        // pointed at again; upload() writes a fresh one when it's generated.
        $this->clearThumbnail($file);
        resolve(ImageProcessor::class)->generateThumbnailFromContents($file, $contents);

        $movedFile = $adapter->upload($file, null, $contents);

        if ($movedFile === false) {
            throw new ValidationException(['file' => 'Could not move the file to public storage.']);
        }

        $this->getPrivateDir()->delete($privatePath);

        $movedFile->upload_method = $this->setMethod($adapter);

        return $movedFile;
    }

    /**
     * Nothing of the file may stay publicly reachable, so the public copy and
     * its thumbnail must both be removed; if they can't be, the move is undone.
     */
    public function moveFileToPrivate(File $file, User $actor): File
    {
        $originalFile = clone $file;
        // The original is being deleted, so it must be resolved from where it
        // was stored rather than from the current mime mapping.
        $adapter = $this->getStorageAdapterForFile($originalFile);

        $failed = new ValidationException(['file' => 'Could not move the file to private storage.']);

        if ($adapter === null) {
            throw $failed;
        }

        if (!$this->getPrivateDir()->put($file->path, $this->readStoredContents($file, $adapter, $actor))) {
            throw $failed;
        }

        if (!resolve(FileRepository::class)->deleteFromStorage($originalFile, $adapter)) {
            $this->getPrivateDir()->delete($file->path);
            $this->forgetMissingThumbnail($file, $adapter);

            throw $failed;
        }

        $file->upload_method = $this->setMethod();
        $file->url = $this->getFilePrivateUrl($file);
        $this->clearThumbnail($file);

        return $file;
    }

    /**
     * Read from the storage itself where the adapter can, rather than fetching
     * the public URL, which a private bucket refuses.
     */
    protected function readStoredContents(File $file, UploadAdapter $adapter, User $actor): string
    {
        if ($adapter instanceof Flysystem) {
            try {
                return $adapter->read($file);
            } catch (FilesystemException) {
                throw new ValidationException(['file' => 'Could not read the file from storage.']);
            }
        }

        /** @var TextResponse $downloadedFile */
        $downloadedFile = resolve(Dispatcher::class)->dispatch(new Download($file->uuid, $actor));

        return $downloadedFile->getBody()->getContents();
    }

    /**
     * The thumbnail is deleted before the file, so a failed move can leave the
     * file without it: stop pointing previews at an object that is gone.
     */
    protected function forgetMissingThumbnail(File $file, UploadAdapter $adapter): void
    {
        if (!$file->thumbnail_path || !$adapter instanceof Flysystem) {
            return;
        }

        try {
            if ($adapter->exists($file->thumbnail_path)) {
                return;
            }
        } catch (FilesystemException) {
            return;
        }

        $this->clearThumbnail($file);
        $file->save();
    }

    protected function clearThumbnail(File $file): void
    {
        $file->thumbnail_path = null;
        $file->thumbnail_url = null;
        $file->thumbnail_width = null;
        $file->thumbnail_height = null;
    }

    private function getPrivateDir(): Cloud
    {
        /** @var Factory $factory */
        $factory = resolve(Factory::class);

        return $factory->disk('private-shared');
    }

    private function getFilePrivateUrl(File $file): string
    {
        return resolve(UrlGenerator::class)->to('api')->route('fof-upload.download.uuid', [
            'uuid' => $file->uuid,
        ]);
    }

    public function setMethod(?UploadAdapter $adapter = null): string
    {
        if (!$adapter) {
            return 'private-shared';
        }

        // Prefer the canonical key stamped by Manager::instantiate(), which is
        // always the exact key used during adapter registration. This handles
        // third-party adapters whose class name differs from their registration
        // key (e.g. class BlomstraObjectStorage registered as 'blomstra').
        if (property_exists($adapter, 'adapterKey') && $adapter->adapterKey !== '') {
            return $adapter->adapterKey;
        }

        // Fallback for adapters constructed outside Manager (should be rare).
        $className = Str::afterLast($adapter::class, '\\');

        return match ($className) {
            'AwsS3' => 'aws-s3',
            default => Str::lower($className),
        };
    }
}
