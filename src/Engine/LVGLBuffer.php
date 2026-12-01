<?php

namespace Jovian\Rendering\LVGL\Engine;

use lv_draw_buf_t;

/**
 * A draw buffer LVGL allocated, freed when the last reference to this object goes. ext-lvgl frees nothing when a PHP
 * reference goes, so a buffer that must outlive a frame (a frame's own memory, held by the PixelMemory it gave) is
 * held through this. A buffer LVGL already freed, at lv_deinit() or by an earlier destroy, holds address 0 and is
 * left alone.
 */
class LVGLBuffer
{
    public function __construct(public readonly lv_draw_buf_t $buffer) {}

    public function destroy(): void
    {
        if($this->buffer->pointer() !== 0)
        {
            lv_draw_buf_destroy($this->buffer);
        }
    }

    public function __destruct()
    {
        $this->destroy();
    }
}
