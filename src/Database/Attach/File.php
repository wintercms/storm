<?php

namespace Winter\Storm\Database\Attach;

use Exception;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Stringable;
use Symfony\Component\HttpFoundation\File\File as FileObj;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Winter\Storm\Database\Model;
use Winter\Storm\Exception\ApplicationException;
use Winter\Storm\Network\Http;
use Winter\Storm\Support\Arr;
use Winter\Storm\Support\Facades\File as FileHelper;
use Winter\Storm\Support\Str;
use Winter\Storm\Support\Svg;

/**
 * File attachment model
 *
 * @author Alexey Bobkov, Samuel Georges
 *
 * @property string $file_name The name of the file
 * @property int $file_size The size of the file
 * @property string $content_type The MIME type of the file
 * @property string $disk_name The generated disk name of the file
 * @property array $metadata Array for storing metadata about the file
 */
class File extends Model
{
    use \Winter\Storm\Database\Traits\Sortable;

    /**
     * @var string The table associated with the model.
     */
    protected $table = 'files';

    /**
     * @var array Relations
     */
    public $morphTo = [
        'attachment' => [],
    ];

    /**
     * @var array<int, string> The attributes that are mass assignable.
     */
    protected $fillable = [
        'file_name',
        'title',
        'description',
        'field',
        'attachment_id',
        'attachment_type',
        'is_public',
        'sort_order',
        'metadata',
        'data',
    ];

    /**
     * @var string[] The attributes that aren't mass assignable.
     */
    protected $guarded = [];

    /**
     * @var string[] The attributes that should be cast to JSON
     */
    protected $jsonable = ['metadata'];

    /**
     * @var string[] Resize modes a thumbnail can be generated with, matching those the resizer supports.
     */
    public static $thumbModes = ['exact', 'portrait', 'landscape', 'auto', 'crop', 'fit'];

    /**
     * @var string[] Known image extensions.
     */
    public static $imageExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'];

    /**
     * @var array<int, string> Hidden fields from array/json access
     */
    protected $hidden = ['attachment_type', 'attachment_id', 'is_public'];

    /**
     * @var array<int, string> Add fields to array/json access
     */
    protected $appends = ['path', 'extension'];

    /**
     * @var mixed A local file name or an instance of an uploaded file,
     * objects of the \Symfony\Component\HttpFoundation\File\UploadedFile class.
     */
    public $data = null;

    /**
     * @var array Mime types
     */
    protected $autoMimeTypes = [
        'docx' => 'application/msword',
        'xlsx' => 'application/excel',
        'gif'  => 'image/gif',
        'png'  => 'image/png',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'pdf'  => 'application/pdf',
        'svg'  => 'image/svg+xml',
    ];

    /**
     * @var string[] Content types a browser renders as a document that may run script in the
     * origin that served it. The content type recorded for a file is derived from its bytes,
     * which need not agree with the name it was stored under, so files of these types are
     * served as a download rather than displayed in place.
     */
    public static $scriptableMimeTypes = [
        'application/xhtml+xml',
        'application/xml',
        'application/xslt+xml',
        'image/svg+xml',
        'text/html',
        'text/xml',
        'text/xsl',
    ];

    //
    // Constructors
    //

    /**
     * Creates a file object from a file an uploaded file.
     */
    public function fromPost(UploadedFile $uploadedFile): static
    {
        $this->file_name = $uploadedFile->getClientOriginalName();
        $this->file_size = $uploadedFile->getSize();
        $this->content_type = $uploadedFile->getMimeType();
        $this->disk_name = $this->generateFilenameForDisk();

        /*
         * getRealPath() can be empty for some environments (IIS)
         */
        $realPath = empty(trim($uploadedFile->getRealPath()))
            ? $uploadedFile->getPath() . DIRECTORY_SEPARATOR . $uploadedFile->getFileName()
            : $uploadedFile->getRealPath();

        if (!$this->putFile($realPath, $this->disk_name)) {
            throw new ApplicationException('The file failed to be stored');
        }

        return $this;
    }

    /**
     * Creates a file object from a file on the local filesystem.
     */
    public function fromFile(string $filePath, ?string $filename = null): static
    {
        $file = new FileObj($filePath);
        $this->file_name = empty($filename) ? $file->getFilename() : $filename;
        $this->file_size = $file->getSize();
        $this->content_type = $file->getMimeType();
        $this->disk_name = $this->generateFilenameForDisk();

        $this->putFile($file->getRealPath(), $this->disk_name);

        return $this;
    }

    /**
     * Creates a file object from a file on the disk returned by $this->getDisk()
     */
    public function fromStorage(string $filePath): static
    {
        $disk = $this->getDisk();

        if (!$disk->exists($filePath)) {
            throw new InvalidArgumentException(sprintf('File `%s` was not found on the storage disk', $filePath));
        }

        if (empty($this->file_name)) {
            $this->file_name = basename($filePath);
        }
        if (empty($this->content_type)) {
            $this->content_type = $disk->mimeType($filePath);
        }

        $this->file_size = $disk->size($filePath);
        $this->disk_name = $this->generateFilenameForDisk();

        if (!$disk->copy($filePath, $this->getDiskPath())) {
            throw new ApplicationException(sprintf('Unable to copy `%s` to `%s`', $filePath, $this->getDiskPath()));
        }

        return $this;
    }

    /**
     * Creates a file object from raw data.
     */
    public function fromData(mixed $data, string $filename): static
    {
        $tempName = str_replace('.', '', uniqid('', true)) . '.tmp';
        $tempPath = temp_path($tempName);
        FileHelper::put($tempPath, $data);

        $file = $this->fromFile($tempPath, basename($filename));
        FileHelper::delete($tempPath);

        return $file;
    }

    /**
     * Creates a file object from url
     */
    public function fromUrl(string $url, ?string $filename = null): static
    {
        $data = Http::get($url);

        if ($data->code != 200) {
            throw new Exception(sprintf('Error getting file "%s", error code: %d', $data->url, $data->code));
        }

        if (empty($filename)) {
            // Parse the URL to get the path info
            $filePath = parse_url($data->url, PHP_URL_PATH);

            // Get the filename from the path
            $filename = pathinfo($filePath)['filename'];

            // Attempt to detect the extension from the reported Content-Type, fall back to the original path extension
            // if not able to guess
            $mimesToExt = array_flip($this->autoMimeTypes);
            $headers = array_change_key_case($data->headers, CASE_LOWER);
            if (!empty($headers['content-type']) && isset($mimesToExt[$headers['content-type']])) {
                $ext = $mimesToExt[$headers['content-type']];
            } else {
                $ext = pathinfo($filePath)['extension'] ?? '';
            }

            if (!empty($ext)) {
                $ext = '.' . $ext;
            }

            // Generate the filename
            $filename = "{$filename}{$ext}";
        }

        return $this->fromData($data, $filename);
    }

    //
    // Attribute accessors & mutators
    //

    /**
     * Accessor for $this->path
     */
    public function getPathAttribute(): string
    {
        return $this->getPath();
    }

    /**
     * Accessor for $this->extension
     */
    public function getExtensionAttribute(): string
    {
        return $this->getExtension();
    }

    /**
     * Used only when filling attributes.
     */
    public function setDataAttribute(mixed $value): void
    {
        $this->data = $value;
    }

    /**
     * Accessor for $this->width
     *
     * Returns `null` if this file is not an image.
     */
    public function getWidthAttribute(): string|int|null
    {
        if ($this->isImage()) {
            $dimensions = $this->getImageDimensions();

            return $dimensions[0];
        }

        return null;
    }

    /**
     * Accessor for $this->height
     *
     * Returns `null` if this file is not an image.
     */
    public function getHeightAttribute(): string|int|null
    {
        if ($this->isImage()) {
            $dimensions = $this->getImageDimensions();

            return $dimensions[1];
        }

        return null;
    }

    /**
     * Accessor for $this->size, returns file size in human format.
     */
    public function getSizeAttribute(): string
    {
        return $this->sizeToString();
    }

    //
    // Raw output
    //

    /**
     * Outputs the raw file contents.
     *
     * @param string $disposition The Content-Disposition to set, defaults to `inline`
     * @param bool $returnResponse Defaults to `false`, returns a Response object instead of directly outputting to the
     *  browser
     * @return \Illuminate\Http\Response|void
     */
    public function output($disposition = 'inline', $returnResponse = false)
    {
        $contentType = $this->getContentType();

        $response = response($this->getContents())->withHeaders([
            'Content-type'           => $contentType,
            'Content-Disposition'    => $this->makeDisposition($disposition, $this->file_name, $contentType),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'private, no-store, no-cache, must-revalidate, max-age=0',
            'Accept-Ranges'          => 'bytes',
            'Content-Length'         => $this->file_size,
        ]);

        if ($returnResponse) {
            return $response;
        }

        $response->sendHeaders();
        $response->sendContent();
    }

    /**
     * Outputs the raw thumbfile contents.
     *
     * @param int $width
     * @param int $height
     * @param array $options [
     *                  'mode'      => 'auto',
     *                  'offset'    => [0, 0],
     *                  'quality'   => 90,
     *                  'sharpen'   => 0,
     *                  'interlace' => false,
     *                  'extension' => 'auto',
     *                  'disposition' => 'inline',
     *              ]
     * @param bool $returnResponse Defaults to `false`, returns a Response object instead of directly outputting to the
     *  browser
     * @return \Illuminate\Http\Response|void
     */
    public function outputThumb($width, $height, $options = [], $returnResponse = false)
    {
        // getThumb() stores the thumbnail under integer sizes, so the same values are needed to read it back
        $width = (int) $width;
        $height = (int) $height;

        $disposition = array_get($options, 'disposition', 'inline');
        $options = $this->getDefaultThumbOptions($options);
        $this->getThumb($width, $height, $options);
        $thumbFile = $this->getThumbFilename($width, $height, $options);
        $contents = $this->getContents($thumbFile);
        $contentType = $this->getThumbContentType($thumbFile);

        $response = response($contents)->withHeaders([
            'Content-type'           => $contentType,
            'Content-Disposition'    => $this->makeDisposition($disposition, basename($thumbFile), $contentType),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'private, no-store, no-cache, must-revalidate, max-age=0',
            'Accept-Ranges'          => 'bytes',
            'Content-Length'         => mb_strlen($contents, '8bit'),
        ]);

        if ($returnResponse) {
            return $response;
        }

        $response->sendHeaders();
        $response->sendContent();
    }

    /**
     * Builds the `Content-Disposition` header for a raw file response.
     *
     * `inline` is only honoured for content types the browser treats as a passive resource;
     * anything in `$scriptableMimeTypes` is served as a download instead.
     */
    protected function makeDisposition(string $disposition, string $filename, ?string $contentType): string
    {
        $contentType = strtolower(trim(Str::before((string) $contentType, ';')));

        if (
            $disposition === HeaderUtils::DISPOSITION_INLINE
            && in_array($contentType, static::$scriptableMimeTypes)
        ) {
            $disposition = HeaderUtils::DISPOSITION_ATTACHMENT;
        }

        $filename = basename(str_replace('\\', '/', $filename));

        // RFC 6266 limits the `filename` parameter to ASCII and forbids `%` in it; the real
        // name is carried by the `filename*` parameter that makeDisposition() adds for us.
        $fallback = preg_replace('/[^\x20-\x7e]|%/', '_', Str::ascii($filename));

        return HeaderUtils::makeDisposition($disposition, $filename, $fallback);
    }

    /**
     * Returns the content type of a generated thumbnail.
     *
     * A thumbnail is re-encoded from the extension it is stored under, so its own name
     * describes it; the content type recorded for the file it came from describes the
     * original bytes, which the thumbnail no longer carries.
     */
    protected function getThumbContentType(string $thumbFile): ?string
    {
        $extension = strtolower(FileHelper::extension($thumbFile));

        return $this->autoMimeTypes[$extension] ?? $this->getContentType();
    }

    //
    // Getters
    //

    /**
     * Returns the cache key used for the hasFile method
     */
    public function getCacheKey(?string $path = null): string
    {
        if (empty($path)) {
            $path = $this->getDiskPath();
        }

        return 'file_exists::' . $path;
    }

    /**
     * Returns the file name without path
     */
    public function getFilename(): string
    {
        return $this->file_name;
    }

    /**
     * Returns the file extension.
     */
    public function getExtension(): string
    {
        return FileHelper::extension($this->file_name);
    }

    /**
     * Returns the last modification date as a UNIX timestamp.
     */
    public function getLastModified(?string $fileName = null): int
    {
        return $this->storageCmd('lastModified', $this->getDiskPath($fileName));
    }

    /**
     * Returns the file content type.
     *
     * Returns `null` if the file content type cannot be determined.
     */
    public function getContentType(): ?string
    {
        if ($this->content_type !== null) {
            return $this->content_type;
        }

        $ext = $this->getExtension();
        if (isset($this->autoMimeTypes[$ext])) {
            return $this->content_type = $this->autoMimeTypes[$ext];
        }

        return null;
    }

    /**
     * Get file contents from storage device.
     */
    public function getContents(?string $fileName = null): mixed
    {
        return $this->storageCmd('get', $this->getDiskPath($fileName));
    }

    /**
     * Returns the public address to access the file.
     */
    public function getPath(?string $fileName = null): string
    {
        if (empty($fileName)) {
            $fileName = $this->disk_name;
        }
        return $this->getPublicPath() . $this->getPartitionDirectory() . $fileName;
    }

    /**
     * Returns a local path to this file. If the file is stored remotely,
     * it will be downloaded to a temporary directory.
     */
    public function getLocalPath(): string
    {
        if ($this->isLocalStorage()) {
            return $this->getLocalRootPath() . '/' . $this->getDiskPath();
        }

        $itemSignature = md5($this->getPath()) . $this->getLastModified();

        $cachePath = $this->getLocalTempPath($itemSignature . '.' . $this->getExtension());

        if (!FileHelper::exists($cachePath)) {
            $this->copyStorageToLocal($this->getDiskPath(), $cachePath);
        }

        return $cachePath;
    }

    /**
     * Returns the path to the file, relative to the storage disk.
     */
    public function getDiskPath(?string $fileName = null): string
    {
        if (empty($fileName)) {
            $fileName = $this->disk_name;
        }
        return $this->getStorageDirectory() . $this->getPartitionDirectory() . $fileName;
    }

    /**
     * Determines if the file is flagged "public" or not.
     */
    public function isPublic(): bool
    {
        if (array_key_exists('is_public', $this->attributes)) {
            return (bool) $this->attributes['is_public'];
        }

        if (isset($this->is_public)) {
            return (bool) $this->is_public;
        }

        return true;
    }

    /**
     * Returns the file size as string.
     */
    public function sizeToString(): string
    {
        return FileHelper::sizeToString($this->file_size);
    }

    //
    // Events
    //

    /**
     * Before the model is saved
     * - check if new file data has been supplied, eg: $model->data = Input::file('something');
     *
     * @return void
     */
    public function beforeSave()
    {
        /*
         * Process the data property
         */
        if ($this->data !== null) {
            if ($this->data instanceof UploadedFile) {
                $this->fromPost($this->data);
            } elseif (file_exists($this->data)) {
                $this->fromFile($this->data);
            } else {
                $this->fromStorage($this->data);
            }

            $this->data = null;
        }
    }

    /**
     * After model is deleted
     * - clean up it's thumbnails
     *
     * @return void
     */
    public function afterDelete()
    {
        try {
            $this->deleteThumbs();
            $this->deleteFile();
        } catch (Exception $ex) {
        }
    }

    //
    // Image handling
    //

    /**
     * Checks if the file extension is an image and returns true or false.
     */
    public function isImage(): bool
    {
        return in_array(strtolower($this->getExtension()), static::$imageExtensions);
    }

    /**
     * Get image dimensions
     */
    protected function getImageDimensions(): array|false
    {
        if (!empty($this->metadata['internal']['dimensions'])) {
            return $this->metadata['internal']['dimensions'];
        }

        $metadata = $this->metadata ?? [];
        Arr::set($metadata, 'internal.dimensions', getimagesize($this->getLocalPath()));
        $this->metadata = $metadata;
        $this->save();

        return $this->metadata['internal']['dimensions'];
    }

    /**
     * Generates and returns a thumbnail path.
     *
     * @param integer $width
     * @param integer $height
     * @param array $options [
     *                  'mode'      => 'auto',
     *                  'offset'    => [0, 0],
     *                  'quality'   => 90,
     *                  'sharpen'   => 0,
     *                  'interlace' => false,
     *                  'extension' => 'auto',
     *              ]
     * @return string The URL to the generated thumbnail
     */
    public function getThumb($width, $height, $options = [])
    {
        if (!$this->isImage()) {
            return $this->getPath();
        }

        $width = (int) $width;
        $height = (int) $height;

        $options = $this->getDefaultThumbOptions($options);

        $thumbFile = $this->getThumbFilename($width, $height, $options);
        $thumbPath = $this->getDiskPath($thumbFile);
        $thumbPublic = $this->getPath($thumbFile);

        if (!$this->hasFile($thumbFile)) {
            $this->makeThumb($thumbFile, $thumbPath, $width, $height, $options);
        }

        return $thumbPublic;
    }

    /**
     * Generates a thumbnail filename.
     *
     * @param integer $width
     * @param integer $height
     * @param array $options [
     *                  'mode'      => 'auto',
     *                  'offset'    => [0, 0],
     *                  'quality'   => 90,
     *                  'sharpen'   => 0,
     *                  'interlace' => false,
     *                  'extension' => 'auto',
     *              ]
     * @return string The filename of the thumbnail
     */
    public function getThumbFilename($width, $height, $options = [])
    {
        $options = $this->getDefaultThumbOptions($options);
        return implode('_', [
            'thumb',
            (string) $this->id,
            (string) $width,
            (string) $height,
            (string) $options['offset'][0],
            (string) $options['offset'][1],
            (string) $options['mode'] . '.' . (string) $options['extension'],
        ]);
    }

    /**
     * Returns the default thumbnail options.
     */
    protected function getDefaultThumbOptions(array|string $override = []): array
    {
        $defaultOptions = [
            'mode'      => 'auto',
            'offset'    => [0, 0],
            'quality'   => 90,
            'sharpen'   => 0,
            'interlace' => false,
            'extension' => 'auto',
        ];

        if (!is_array($override)) {
            $override = ['mode' => $override];
        }

        $options = array_merge($defaultOptions, $override);

        /*
         * The mode is part of the thumbnail's filename, so only the modes the resizer supports are kept. Anything else could only ever produce the broken image placeholder.
         */
        $mode = $options['mode'];
        $mode = is_string($mode) || $mode instanceof Stringable ? strtolower((string) $mode) : 'auto';
        $options['mode'] = in_array($mode, static::$thumbModes, true) ? $mode : 'auto';

        if (strtolower($options['extension']) == 'auto') {
            $options['extension'] = $this->getExtension();
        }

        $options['extension'] = strtolower($options['extension']);

        /*
         * The extension names a file that gets written to the uploads disk, and callers take it
         * from request data -- `Backend\Controllers\Files::thumb()` reads it from a URL segment.
         * A thumbnail is only ever written by `Resizer::save()`, which encodes just the formats
         * in $imageExtensions, or by `BrokenImage`, which writes a PNG; anything else would let
         * the caller choose a filename for a format that can never be produced.
         */
        if (!in_array($options['extension'], static::$imageExtensions, true)) {
            $options['extension'] = 'png';
        }

        return $options;
    }

    /**
     * Generate a thumbnail
     */
    protected function makeThumb(string $thumbFile, string $thumbPath, int $width, int $height, array $options = []): void
    {
        // Get the local path to the source image
        $sourceImage = $this->getLocalPath();

        // Get the local path to the generated thumbnail
        $resizedImage = $this->isLocalStorage()
            ? $this->getLocalRootPath() . '/' . $thumbPath
            : $this->getLocalTempPath($thumbFile);

        /*
         * Handle a broken source image
         */
        if (!$this->hasFile($this->disk_name)) {
            BrokenImage::copyTo($resizedImage);
        } else {
            /*
            * Generate thumbnail
            */
            try {
                Resizer::open($sourceImage)
                    ->resize($width, $height, $options)
                    ->save($resizedImage)
                ;
            } catch (Exception $ex) {
                Log::error($ex);
                BrokenImage::copyTo($resizedImage);
            }
        }

        // Handle cleanup based on the storage disk location, local or remote
        if ($this->isLocalStorage()) {
            // Ensure that the generated thumbnail has the correct permissions on local
            FileHelper::chmod($resizedImage);
        } else {
            // Copy the generated thumbnail to the remote disk
            $this->copyLocalToStorage($resizedImage, $thumbPath);

            // Remove the temporary generated thumbnail
            FileHelper::delete($resizedImage);
        }
    }

    /**
     * Delete all thumbnails for this file.
     */
    public function deleteThumbs(): void
    {
        $pattern = 'thumb_'.$this->id.'_';

        $directory = $this->getStorageDirectory() . $this->getPartitionDirectory();
        $allFiles = $this->storageCmd('files', $directory);
        $collection = [];
        foreach ($allFiles as $file) {
            if (starts_with(basename($file), $pattern)) {
                $collection[] = $file;
            }
        }

        /*
         * Delete the collection of files
         */
        if (!empty($collection)) {
            if ($this->isLocalStorage()) {
                FileHelper::delete($collection);
            } else {
                $this->getDisk()->delete($collection);
            }
        }
    }

    //
    // File handling
    //

    /**
     * Generates a unique filename to use for storing the file on the disk
     */
    protected function generateFilenameForDisk(): string
    {
        if ($this->disk_name !== null) {
            return $this->disk_name;
        }

        $ext = strtolower($this->getExtension());

        // If file was uploaded without extension, attempt to guess it
        if (!$ext && $this->data instanceof UploadedFile) {
            $ext = $this->data->guessExtension();
        }

        $name = str_replace('.', '', uniqid('', true));

        return !empty($ext) ? $name . '.' . $ext : $name;
    }

    /**
     * Returns a temporary local path to work from.
     */
    protected function getLocalTempPath(?string $path = null): string
    {
        if (!$path) {
            return $this->getTempPath() . '/' . md5($this->getDiskPath()) . '.' . $this->getExtension();
        }

        return $this->getTempPath() . '/' . $path;
    }

    /**
     * Saves a file
     */
    protected function putFile(string $sourcePath, ?string $destinationFileName = null): bool
    {
        if (!$destinationFileName) {
            $destinationFileName = $this->disk_name;
        }

        $destinationFolder = $this->getStorageDirectory() . $this->getPartitionDirectory();
        $destinationPath = $destinationFolder . $destinationFileName;

        // Filter SVG files
        if (pathinfo($destinationPath, PATHINFO_EXTENSION) === 'svg') {
            file_put_contents($sourcePath, Svg::extract($sourcePath));
        }

        if (!$this->isLocalStorage()) {
            return $this->copyLocalToStorage($sourcePath, $destinationPath);
        }

        /*
         * Using local storage, tack on the root path and work locally
         * this will ensure the correct permissions are used.
         */
        $destinationFolder = $this->getLocalRootPath() . '/' . $destinationFolder;
        $destinationPath = $destinationFolder . $destinationFileName;

        /*
         * Verify the directory exists, if not try to create it. If creation fails
         * because the directory was created by a concurrent process then proceed,
         * otherwise trigger the error.
         */
        if (
            !FileHelper::isDirectory($destinationFolder) &&
            !FileHelper::makeDirectory($destinationFolder, 0777, true, true)
        ) {
            trigger_error(error_get_last()['message'], E_USER_WARNING);
        }

        return FileHelper::copy($sourcePath, $destinationPath);
    }

    /**
     * Delete file contents from storage device.
     */
    protected function deleteFile(?string $fileName = null): void
    {
        if (!$fileName) {
            $fileName = $this->disk_name;
        }

        $directory = $this->getStorageDirectory() . $this->getPartitionDirectory();
        $filePath = $directory . $fileName;

        if ($this->storageCmd('exists', $filePath)) {
            $this->storageCmd('delete', $filePath);
        }

        Cache::forget($this->getCacheKey($filePath));
        $this->deleteEmptyDirectory($directory);
    }

    /**
     * Check file exists on storage device.
     */
    protected function hasFile(?string $fileName = null): bool
    {
        $filePath = $this->getDiskPath($fileName);

        $result = Cache::rememberForever($this->getCacheKey($filePath), function () use ($filePath) {
            return $this->storageCmd('exists', $filePath);
        });

        // Forget negative results
        if (!$result) {
            Cache::forget($this->getCacheKey($filePath));
        }

        return $result;
    }

    /**
     * Checks if directory is empty then deletes it, three levels up to match the partition directory.
     */
    protected function deleteEmptyDirectory(?string $dir = null): void
    {
        if (!$this->isDirectoryEmpty($dir)) {
            return;
        }

        $this->storageCmd('deleteDirectory', $dir);

        $dir = dirname($dir);
        if (!$this->isDirectoryEmpty($dir)) {
            return;
        }

        $this->storageCmd('deleteDirectory', $dir);

        $dir = dirname($dir);
        if (!$this->isDirectoryEmpty($dir)) {
            return;
        }

        $this->storageCmd('deleteDirectory', $dir);
    }

    /**
     * Returns true if a directory contains no files.
     *
     * @param string|null $dir Directory to check.
     */
    protected function isDirectoryEmpty(?string $dir = null): bool
    {
        return count($this->storageCmd('allFiles', $dir)) === 0;
    }

    //
    // Storage interface
    //

    /**
     * Calls a method against File or Storage depending on local storage.
     *
     * This allows local storage outside the storage/app folder and is also good for performance. For local storage,
     * *every* argument is prefixed with the local root path. Props to Laravel for the unified interface.
     *
     * @return mixed
     */
    protected function storageCmd()
    {
        $args = func_get_args();
        $command = array_shift($args);
        $result = null;

        if ($this->isLocalStorage()) {
            $interface = 'File';
            $path = $this->getLocalRootPath();
            $args = array_map(function ($value) use ($path) {
                return $path . '/' . $value;
            }, $args);

            $result = forward_static_call_array([$interface, $command], $args);
        } else {
            $result = call_user_func_array([$this->getDisk(), $command], $args);
        }

        return $result;
    }

    /**
     * Copy the Storage to local file
     *
     * @param string $storagePath
     * @param string $localPath
     * @return int The filesize of the copied file.
     */
    protected function copyStorageToLocal($storagePath, $localPath)
    {
        return FileHelper::put($localPath, $this->getDisk()->get($storagePath));
    }

    /**
     * Copy the local file to Storage
     *
     * @param string $storagePath
     * @param string $localPath
     * @return string|bool
     */
    protected function copyLocalToStorage($localPath, $storagePath)
    {
        return $this->getDisk()->put(
            $storagePath,
            FileHelper::get($localPath),
            $this->isPublic() ? ($this->getDisk()->getConfig()['visibility'] ?? 'public') : null
        );
    }

    //
    // Configuration
    //

    /**
     * Returns the maximum size of an uploaded file as configured in php.ini in kilobytes (rounded)
     *
     * @return float
     */
    public static function getMaxFilesize()
    {
        return round(UploadedFile::getMaxFilesize() / 1024);
    }

    /**
     * Define the internal storage path, override this method to define.
     */
    public function getStorageDirectory(): string
    {
        if ($this->isPublic()) {
            return 'public/';
        }

        return 'protected/';
    }

    /**
     * Returns the public URL to the storage directory folder for this model.
     */
    public function getPublicPath(): string
    {
        return $this->getDisk()->url($this->getStorageDirectory());
    }

    /**
     * Define the internal working path, override this method to define.
     *
     * @return string
     */
    public function getTempPath()
    {
        $path = temp_path() . '/uploads';

        if (!FileHelper::isDirectory($path)) {
            FileHelper::makeDirectory($path, 0777, true, true);
        }

        return $path;
    }

    /**
     * Returns the name of the storage disk the file is stored on
     */
    public function getDiskName(): string
    {
        return 'local';
    }

    /**
     * Returns the storage disk the file is stored on
     */
    public function getDisk(): FilesystemAdapter
    {
        return Storage::disk($this->getDiskName());
    }

    /**
     * Returns true if the storage engine is local.
     */
    protected function isLocalStorage(): bool
    {
        return FileHelper::isLocalDisk($this->getDisk());
    }

    /**
     * Generates a partition for the file.
     *
     * For example, returns `/ABC/DE1/234` for an name of `ABCDE1234`.
     */
    protected function getPartitionDirectory(): string
    {
        return implode('/', array_slice(str_split($this->disk_name, 3), 0, 3)) . '/';
    }

    /**
     * If working with local storage, determine the absolute local path.
     */
    protected function getLocalRootPath(): string
    {
        $path = null;

        if ($this->isLocalStorage()) {
            $path = $this->getDisk()->getConfig()['root'] ?? null;
        }

        if (is_null($path)) {
            $path = storage_path('app');
        }

        return $path;
    }
}
