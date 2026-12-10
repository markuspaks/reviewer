<?php

namespace Tests\Unit;

use App\Support\ImageFit;
use PHPUnit\Framework\TestCase;

class ImageFitTest extends TestCase
{
    public function test_an_image_that_fits_is_left_as_it_is(): void
    {
        $file = $this->jpeg(40, 20);

        $this->assertSame([$file, 'image/jpeg'], ImageFit::fit($file, 100, 100_000));
    }

    public function test_an_image_with_a_too_long_side_is_scaled_down_keeping_its_proportions(): void
    {
        [$fitted, $type] = ImageFit::fit($this->jpeg(400, 200), 100, 100_000);

        $this->assertSame('image/png', $type);
        $this->assertSame([100, 50], array_slice(getimagesizefromstring($fitted), 0, 2));
    }

    public function test_an_image_with_a_too_large_file_is_scaled_down_until_the_file_fits(): void
    {
        $file = $this->noise(300, 300);
        $maxBytes = intdiv(strlen($file), 4);

        [$fitted] = ImageFit::fit($file, 300, $maxBytes);

        $this->assertLessThanOrEqual($maxBytes, strlen($fitted));
        $this->assertLessThan(300, getimagesizefromstring($fitted)[0]);
    }

    public function test_an_image_of_a_type_agents_do_not_read_is_converted_to_png(): void
    {
        ob_start();
        imagebmp(imagecreatetruecolor(40, 20));

        [$fitted, $type] = ImageFit::fit(ob_get_clean(), 100, 100_000);

        $this->assertSame('image/png', $type);
        $this->assertSame('image/png', getimagesizefromstring($fitted)['mime']);
    }

    public function test_a_file_that_is_not_an_image_gives_null(): void
    {
        $this->assertNull(ImageFit::fit('not an image'));
    }

    protected function jpeg(int $width, int $height): string
    {
        ob_start();
        imagejpeg(imagecreatetruecolor($width, $height));

        return ob_get_clean();
    }

    /** A PNG that compresses badly, so its file is large for its size. */
    protected function noise(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        mt_srand(1);
        for ($x = 0; $x < $width; $x++) {
            for ($y = 0; $y < $height; $y++) {
                imagesetpixel($image, $x, $y, mt_rand(0, 0xFFFFFF));
            }
        }
        ob_start();
        imagepng($image);

        return ob_get_clean();
    }
}
