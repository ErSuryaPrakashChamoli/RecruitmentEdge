<?php

namespace App\Services\Website;

use App\Enums\WebsitePermission;
use App\Enums\WebsiteRevisionStatus;
use App\Models\User;
use App\Models\WebsiteMedia;
use App\Models\WebsitePost;
use App\Models\WebsiteRevision;
use DomainException;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * The public website's image library (Website → Media). Editors upload JPEG, PNG, WebP or GIF pictures: the server
 * checks the bytes (never the file name or the browser's claim), refuses SVG and anything active, and stores the file
 * on the public disk under website/ with a random, never-reused name, so it can be cached for a year. Pages, settings
 * and posts refer to a picture by its key; a picture still in use cannot be deleted. Photos lose their camera metadata
 * (location, device) when Imagick is available to rewrite them.
 */
#[Scoped]
final class WebsiteMediaLibrary
{
    public const string DISK = 'public';

    public const string DIRECTORY = 'website';

    /**
     * @var array<string, string> mime => extension
     */
    public const array MIMES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];

    public const int MAX_KB = 5120;

    public const int MAX_SIDE = 8000;

    public const string KEY_PATTERN = '[a-z0-9]{24}\.(?:jpg|png|webp|gif)';

    /**
     * @var array<string, WebsiteMedia>|null
     */
    private ?array $memo = null;

    /**
     * Add an uploaded picture to the library.
     *
     * @throws DomainException with a message for the editor
     */
    public function store(string $realPath, string $originalName, ?string $title, ?string $alt, User $actor): WebsiteMedia
    {
        WebsiteAccess::authorize($actor, ...self::uploaders());
        $bytes = is_file($realPath) ? (int) filesize($realPath) : 0;

        if ($bytes <= 0) {
            throw new DomainException('The file is empty.');
        }

        if ($bytes > self::MAX_KB * 1024) {
            throw new DomainException('Pictures can be up to '.(self::MAX_KB / 1024).' MB. Make it smaller (about 2000 pixels wide is plenty) and upload it again.');
        }

        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($realPath);

        if (! array_key_exists($mime, self::MIMES)) {
            throw new DomainException('Upload a JPEG, PNG, WebP or GIF picture. SVG and other files are not accepted.');
        }

        $size = @getimagesize($realPath);

        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            throw new DomainException('That file is not a picture the server can read.');
        }

        if ($size[0] > self::MAX_SIDE || $size[1] > self::MAX_SIDE) {
            throw new DomainException('That picture is too large ('.$size[0].' × '.$size[1].' pixels). Keep each side under '.self::MAX_SIDE.' pixels.');
        }

        $contents = $this->withoutMetadata($realPath, $mime) ?? (string) file_get_contents($realPath);
        $key = Str::lower(Str::random(24)).'.'.self::MIMES[$mime];
        $path = self::DIRECTORY.'/'.$key;
        Storage::disk(self::DISK)->put($path, $contents, ['visibility' => 'public']);

        $media = WebsiteMedia::query()->create([
            'key' => $key,
            'title' => filled($title) ? mb_substr(trim((string) $title), 0, 160) : self::titleFrom($originalName),
            'alt' => filled($alt) ? mb_substr(trim((string) $alt), 0, 250) : null,
            'original_name' => mb_substr(basename($originalName), 0, 190),
            'mime' => $mime,
            'bytes' => strlen($contents),
            'width' => (int) $size[0],
            'height' => (int) $size[1],
            'path' => $path,
            'uploaded_by' => $actor->id,
        ]);
        $this->memo = null;
        WebsiteAudit::record($actor, $media, 'website_media_uploaded', null, ['title' => $media->title, 'mime' => $mime, 'width' => $size[0], 'height' => $size[1]]);

        return $media;
    }

    public function update(WebsiteMedia $media, string $title, ?string $alt, User $actor): void
    {
        WebsiteAccess::authorize($actor, ...self::uploaders());
        $before = $media->only(['title', 'alt']);
        $media->forceFill(['title' => mb_substr(trim($title), 0, 160) ?: $media->title, 'alt' => filled($alt) ? mb_substr(trim((string) $alt), 0, 250) : null])->save();
        $this->memo = null;
        WebsiteAudit::record($actor, $media, 'website_media_updated', $before, $media->only(['title', 'alt']));
    }

    /**
     * @throws DomainException when the picture is still used somewhere
     */
    public function delete(WebsiteMedia $media, User $actor): void
    {
        WebsiteAccess::authorize($actor, ...self::uploaders());
        $usages = $this->usages($media->key);

        if ($usages !== []) {
            throw new DomainException('Still in use: '.implode('; ', array_slice($usages, 0, 4)).(count($usages) > 4 ? ' and more' : '').'. Replace it there first.');
        }

        WebsiteAudit::record($actor, $media, 'website_media_deleted', ['title' => $media->title, 'key' => $media->key], null);
        Storage::disk(self::DISK)->delete($media->path);
        $media->delete();
        $this->memo = null;
    }

    /**
     * Where a picture is used: the draft and the live site (settings, pages, sections) and blog posts.
     *
     * @return list<string>
     */
    public function usages(string $key): array
    {
        $found = [];

        foreach (WebsiteRevision::query()->whereIn('status', [WebsiteRevisionStatus::Draft->value, WebsiteRevisionStatus::Published->value])->get() as $revision) {
            $where = $revision->status === WebsiteRevisionStatus::Draft ? 'the draft' : 'the live site';
            $content = (array) ($revision->content ?? []);

            foreach ((array) ($content['pages'] ?? []) as $page) {
                if (is_array($page) && str_contains((string) json_encode($page), $key)) {
                    $found[] = 'page “'.($page['title'] ?? $page['slug'] ?? '').'” in '.$where;
                }
            }

            foreach (['site' => 'Site and brand', 'seo' => 'Search engines', 'header' => 'Header and menus', 'footer' => 'Footer'] as $section => $label) {
                if (str_contains((string) json_encode($content[$section] ?? null), $key)) {
                    $found[] = $label.' in '.$where;
                }
            }
        }

        foreach (WebsitePost::query()->where('cover', $key)->orWhere('body', 'like', '%'.$key.'%')->get(['id', 'title']) as $post) {
            $found[] = 'blog post “'.$post->title.'”';
        }

        return array_values(array_unique($found));
    }

    /**
     * @return Collection<int, WebsiteMedia> newest first
     */
    public function all(?string $search = null): Collection
    {
        return WebsiteMedia::query()->with('uploader')
            ->when(filled($search), fn ($query) => $query->where(fn ($where) => $where->where('title', 'like', '%'.$search.'%')->orWhere('alt', 'like', '%'.$search.'%')->orWhere('original_name', 'like', '%'.$search.'%')))
            ->orderByDesc('id')->get();
    }

    /**
     * A picture by its key (memoised for the request), or null when it is not in the library.
     */
    public function find(?string $key): ?WebsiteMedia
    {
        $key = trim((string) $key);

        if ($key === '' || ! preg_match('/^'.self::KEY_PATTERN.'$/', $key)) {
            return null;
        }

        if ($this->memo === null) {
            try {
                $this->memo = WebsiteMedia::query()->get()->keyBy('key')->all();
            } catch (Throwable) {
                $this->memo = [];
            }
        }

        return $this->memo[$key] ?? null;
    }

    /**
     * The public address of a picture (absolute, from APP_URL), or null when the key is unknown.
     */
    public function url(?string $key): ?string
    {
        return $this->find($key)?->url();
    }

    /**
     * Picker options (key => label with a small thumbnail), newest first.
     *
     * @return array<string, string>
     */
    public function options(): array
    {
        return $this->all()->mapWithKeys(fn (WebsiteMedia $media): array => [$media->key => self::optionLabel($media)])->all();
    }

    public static function optionLabel(WebsiteMedia $media): string
    {
        return '<span style="display:flex;align-items:center;gap:.6rem"><img src="'.e($media->url()).'" alt="" style="width:2.6rem;height:1.8rem;object-fit:cover;border-radius:.3rem;flex:none;background:#eef2f5" loading="lazy">'
            .'<span>'.e($media->title).' <span style="opacity:.6;font-size:.85em">'.$media->width.'×'.$media->height.'</span></span></span>';
    }

    public static function titleFrom(string $originalName): string
    {
        $name = trim(preg_replace('/[_\-]+/', ' ', pathinfo($originalName, PATHINFO_FILENAME)) ?? '');

        return $name === '' ? 'Picture' : mb_substr(Str::ucfirst($name), 0, 160);
    }

    /**
     * @return list<WebsitePermission> who may work with pictures
     */
    public static function uploaders(): array
    {
        return [WebsitePermission::Content, WebsitePermission::Blog, WebsitePermission::Seo, WebsitePermission::Settings];
    }

    /**
     * The picture rewritten without camera metadata (EXIF, GPS), when Imagick is available; GIFs are kept as they are.
     */
    private function withoutMetadata(string $path, string $mime): ?string
    {
        if ($mime === 'image/gif' || ! class_exists(\Imagick::class)) {
            return null;
        }

        try {
            $image = new \Imagick($path);
            $image->stripImage();
            $blob = $image->getImagesBlob();
            $image->clear();

            return $blob !== '' ? $blob : null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
