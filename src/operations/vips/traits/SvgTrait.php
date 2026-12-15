<?php

/**
 * @copyright Frederic G. Østby
 * @license   http://www.makoframework.com/license
 */

namespace mako\pixel\image\operations\vips\traits;

use Jcupitt\Vips\BlendMode;
use Jcupitt\Vips\Image;

use function sprintf;

/**
 * Common SVG drawing methods.
 */
trait SvgTrait
{
	/**
	 * Composites an SVG overlay onto the image.
	 *
	 * The SVG is built from the provided sprintf template and parameters,
	 * sized to match the image dimensions. An alpha channel is added to the
	 * image if missing, and partial transparency is preserved during
	 * compositing.
	 */
	protected function compositeSvg(Image &$imageResource, string $template, mixed ...$params): void
	{
		$svg = sprintf(<<<'SVG'
			<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d">
				%s
			</svg>
			SVG,
			$imageResource->width,
			$imageResource->height,
			sprintf($template, ...$params)
		);

		$overlay = Image::svgload_buffer($svg);

		if (!$imageResource->hasAlpha()) {
			$imageResource = $imageResource->bandjoin_const(255);
		}

		$imageResource = $imageResource->composite2($overlay, BlendMode::OVER);
	}
}
