<?php

/**
 * @copyright Frederic G. Østby
 * @license   http://www.makoframework.com/license
 */

namespace mako\pixel\image;

use finfo;
use Jcupitt\Vips\BandFormat;
use Jcupitt\Vips\Exception as VipsException;
use Jcupitt\Vips\Image as VipsImage;
use Jcupitt\Vips\Interpretation;
use mako\pixel\image\exceptions\ImageException;
use mako\pixel\image\geometry\Dimensions;
use mako\pixel\image\inspectors\InspectorInterface;
use mako\pixel\image\operations\OperationInterface;
use mako\pixel\image\vips\AccessMode;
use Override;

use function fwrite;
use function in_array;
use function intdiv;
use function pathinfo;
use function round;
use function sprintf;
use function stream_get_contents;
use function strstr;
use function strtolower;

/**
 * Vips.
 *
 * @see https://github.com/libvips/php-vips
 *
 * @extends Image<VipsImage>
 */
class Vips extends Image
{
	/**
	 * Access mode.
	 */
	protected static AccessMode $access = AccessMode::Random;

	/**
	 * Is the image multipage?
	 */
	protected bool $isMultipage = false;

	/**
	 * {@inheritDoc}
	 */
	#[Override]
	final public function __clone()
	{
		$this->imageResource = $this->imageResource->copy();
	}

	/**
	 * {@inheritDoc}
	 */
	#[Override]
	protected function createImageResource(Dimensions $dimensions, Color $fill): object
	{
		$this->mimeType = 'image/png';

		return VipsImage::black(
			$dimensions->width,
			$dimensions->height
		)
		->newFromImage([
			$fill->red,
			$fill->green,
			$fill->blue,
			$fill->alpha,
		])
		->cast(BandFormat::UCHAR)
		->copy(['interpretation' => Interpretation::SRGB]);
	}

	/**
	 * Returns the load options for the specified vips loader.
	 *
	 * The "n" option is only supported by loaders that support paged
	 * (potentially animated) images.
	 *
	 * @return array<string, mixed>
	 */
	protected function getLoadOptions(?string $loader): array
	{
		$options = ['access' => static::$access->value];

		if (in_array($loader, [
			'VipsForeignLoadGifFile', 'VipsForeignLoadGifBuffer',
			'VipsForeignLoadNsgifFile', 'VipsForeignLoadNsgifBuffer',
			'VipsForeignLoadWebpFile', 'VipsForeignLoadWebpBuffer',
			'VipsForeignLoadTiffFile', 'VipsForeignLoadTiffBuffer',
			'VipsForeignLoadHeifFile', 'VipsForeignLoadHeifBuffer',
		], true)) {
			$options['n'] = -1;
		}

		return $options;
	}

	/**
	 * Detects the mime type of the image.
	 *
	 * Uses the vips loader where possible and falls back to finfo for
	 * ambiguous loaders such as magickload, heifload and openslideload.
	 */
	protected function detectMimeType(VipsImage $imageResource, string $source, bool $isBlob): void
	{
		$type = match (strstr($imageResource->get('vips-loader'), 'load', true)) {
			'gif'   => 'gif',
			'jp2k'  => 'jp2',
			'jpeg'  => 'jpeg',
			'jxl'   => 'jxl',
			'png'   => 'png',
			'tiff'  => 'tiff',
			'webp'  => 'webp',
			default => null,
		};

		if ($type !== null) {
			$this->mimeType = $this->normalizeMimeType($type);

			return;
		}

		$finfo = new finfo(FILEINFO_MIME_TYPE);

		$this->mimeType = $isBlob ? $finfo->buffer($source) : $finfo->file($source);
	}

	/**
	 * Detects whether the image is multipage.
	 */
	protected function detectMultipage(VipsImage $imageResource): void
	{
		$this->isMultipage = $imageResource->getType('page-height') !== 0
			&& $imageResource->get('page-height') < $imageResource->height;

		if ($this->isMultipage && static::$access === AccessMode::Sequential) {
			throw new ImageException('Multipage images require the random access mode.');
		}
	}

	/**
	 * {@inheritDoc}
	 */
	#[Override]
	protected function createImageResourceFromPath(string $imagePath): object
	{
		try {
			$imageResource = VipsImage::newFromFile(
				$imagePath,
				$this->getLoadOptions(VipsImage::findLoad($imagePath))
			);
		}
		catch (VipsException $e) {
			throw new ImageException(sprintf('Unable to process the image [ %s ].', $imagePath), previous: $e);
		}

		$this->detectMimeType($imageResource, $imagePath, false);
		$this->detectMultipage($imageResource);

		return $imageResource;
	}

	/**
	 * {@inheritDoc}
	 */
	#[Override]
	protected function createImageResourceFromBlob(string $blob): object
	{
		try {
			$imageResource = VipsImage::newFromBuffer(
				$blob,
				options: $this->getLoadOptions(VipsImage::findLoadBuffer($blob))
			);
		}
		catch (VipsException $e) {
			throw new ImageException('Unable to process the image.', previous: $e);
		}

		$this->detectMimeType($imageResource, $blob, true);
		$this->detectMultipage($imageResource);

		return $imageResource;
	}

	/**
	 * {@inheritDoc}
	 */
	#[Override]
	protected function createImageResourceFromStream(mixed $stream): object
	{
		return $this->createImageResourceFromBlob(stream_get_contents($stream));
	}

	/**
	 * {@inheritDoc}
	 */
	#[Override]
	protected function destroyImageResource(): void
	{
		$this->imageResource = null;
	}

	/**
	 * Returns the vips file suffix and save options for the specified image type or extension.
	 *
	 * @return array{string, array<string, mixed>}
	 */
	protected function getSuffixAndSaveOptions(string $type, int $quality): array
	{
		return match (strtolower($type)) {
			'avif', 'image/avif'                       => ['.avif', ['Q' => $quality]],
			'bmp', 'image/bmp', 'image/x-ms-bmp'       => ['.bmp', []],
			'gif', 'image/gif'                         => ['.gif', []],
			'heic', 'heif', 'image/heic', 'image/heif' => ['.heic', ['Q' => $quality]],
			'jp2', 'image/jp2'                         => ['.jp2', ['Q' => $quality]],
			'jpg', 'jpeg', 'image/jpg', 'image/jpeg'   => ['.jpg', ['Q' => $quality]],
			'jxl', 'image/jxl'                         => ['.jxl', ['Q' => $quality]],
			'png', 'image/png'                         => ['.png', ['compression' => (int) (9 - (round(($quality / 100) * 9)))]],
			'tif', 'tiff', 'image/tiff'                => ['.tif', ['Q' => $quality]],
			'webp', 'image/webp'                       => ['.webp', ['Q' => $quality]],
			default                                    => throw new ImageException(sprintf('Unsupported image type [ %s ].', $type)),
		};
	}

	/**
	 * Returns true if the specified vips file suffix supports multipage and false if not.
	 */
	protected function suffixSupportsMultipage(string $suffix): bool
	{
		return in_array($suffix, ['.gif', '.webp', '.tif'], true);
	}

	/**
	 * Converts partial transparency to binary transparency
	 * while preserving all pixels with non-zero alpha.
	 */
	protected function getGifCompatibleImageResource(VipsImage $image): VipsImage
	{
		if (!$image->hasAlpha()) {
			return $image;
		}

		$image = $image
		->colourspace(Interpretation::SRGB)
		->cast(BandFormat::UCHAR);

		$alpha = $image->extract_band($image->bands - 1);

		return $image
		->extract_band(0, ['n' => $image->bands - 1])
		->bandjoin($alpha->more(0)->ifthenelse(255, 0));
	}

	/**
	 * Returns the first page of the image.
	 */
	protected function getFirstPage(): VipsImage
	{
		return $this->imageResource->crop(
			0,
			0,
			$this->imageResource->width,
			$this->imageResource->get('page-height')
		);
	}

	/**
	 * Returns the image resource prepared for saving with the specified suffix.
	 *
	 * Multipage images are reduced to their first page when saving
	 * to a format that doesn't support multiple pages.
	 */
	protected function getSaveableImageResource(string $suffix): VipsImage
	{
		if ($suffix === '.gif') {
			return $this->getGifCompatibleImageResource($this->imageResource);
		}

		if ($this->isMultipage && !$this->suffixSupportsMultipage($suffix)) {
			return $this->getFirstPage();
		}

		return $this->imageResource;
	}

	/**
	 * {@inheritDoc}
	 */
	#[Override]
	protected function getImageResourceAsBlob(?string $type, int $quality): string
	{
		[$suffix, $options] = $this->getSuffixAndSaveOptions($type ?? $this->mimeType, $quality);

		return $this->getSaveableImageResource($suffix)->writeToBuffer($suffix, $options);
	}

	/**
	 * {@inheritDoc}
	 */
	#[Override]
	protected function writeImageResourceToStream(mixed $stream, ?string $type = null, int $quality = 95): void
	{
		fwrite($stream, $this->getImageResourceAsBlob($type, $quality));
	}

	/**
	 * {@inheritDoc}
	 */
	#[Override]
	protected function saveImageResource(string $imagePath, int $quality): void
	{
		[$suffix, $options] = $this->getSuffixAndSaveOptions(pathinfo($imagePath, PATHINFO_EXTENSION), $quality);

		$this->getSaveableImageResource($suffix)->writeToFile($imagePath, $options);
	}

	/**
	 * Sets the libvips access mode.
	 *
	 * Random access (the default) supports all operations and inspectors.
	 * Sequential access is faster and uses less memory but only supports
	 * single-pass pipelines; operations that read pixels out of order
	 * (e.g. pixel inspection or arbitrary rotation) will fail.
	 */
	public static function setAccessMode(AccessMode $access): void
	{
		static::$access = $access;
	}

	/**
	 * {@inheritDoc}
	 */
	#[Override]
	public function getWidth(): int
	{
		return $this->imageResource->width;
	}

	/**
	 * {@inheritDoc}
	 */
	#[Override]
	public function getHeight(): int
	{
		if ($this->isMultipage) {
			return $this->imageResource->get('page-height');
		}

		return $this->imageResource->height;
	}

	/**
	 * {@inheritDoc}
	 */
	#[Override]
	public function inspect(InspectorInterface $inspector): mixed
	{
		if (!$this->isMultipage) {
			return $inspector->inspect($this->imageResource);
		}

		return $inspector->inspect($this->getFirstPage());
	}

	/**
	 * {@inheritDoc}
	 */
	#[Override]
	public function apply(OperationInterface $operation): static
	{
		if (!$this->isMultipage) {
			return parent::apply($operation);
		}

		$pageHeight = $this->imageResource->get('page-height');
		$pageCount = intdiv($this->imageResource->height, $pageHeight);
		$width = $this->imageResource->width;

		$pages = [];

		for ($i = 0; $i < $pageCount; $i++) {
			$page = $this->imageResource->crop(0, $i * $pageHeight, $width, $pageHeight);

			$operation->apply($page);

			$pages[] = $page;
		}

		$this->imageResource = VipsImage::arrayjoin($pages, ['across' => 1])->copy();

		$this->imageResource->set('page-height', $pages[0]->height);

		return $this;
	}
}
