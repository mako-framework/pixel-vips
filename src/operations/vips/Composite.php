<?php

/**
 * @copyright Frederic G. Østby
 * @license   http://www.makoframework.com/license
 */

namespace mako\pixel\image\operations\vips;

use Jcupitt\Vips\BlendMode;
use Jcupitt\Vips\Image;
use Jcupitt\Vips\Interpretation;
use mako\pixel\image\operations\Composite as CompositeOperation;
use mako\pixel\image\Vips;
use Override;

/**
 * {@inheritDoc}
 *
 * @extends CompositeOperation<Vips>
 */
class Composite extends CompositeOperation
{
	/**
	 * {@inheritDoc}
	 *
	 * @param Image &$imageResource
	 */
	#[Override]
	public function apply(object &$imageResource): void
	{
		if ($imageResource->interpretation === Interpretation::MULTIBAND) {
			$imageResource = $imageResource->colourspace(Interpretation::SRGB);
		}

		$composite = $this->image->getImageResource();

		if ($composite->interpretation === Interpretation::MULTIBAND) {
			$composite = $composite->colourspace(Interpretation::SRGB);
		}

		$imageResource = $imageResource->composite2(
			$composite,
			BlendMode::OVER,
			['x' => $this->position->x, 'y' => $this->position->y]
		);
	}
}
