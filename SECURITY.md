# Security Policy

## Supported versions

Venusian is pre-1.0. No 0.x release receives security fixes or advisories; fixes land in the
next release line. Security support starts with 1.0.

| Version | Security fixes |
|---------|----------------|
| < 1.0   | No             |

## Reporting a vulnerability

Please don't open a public issue for a security problem.

Report it privately through GitHub: the **Report a vulnerability** button on this repository's
**Security** tab. If that isn't available, email **info@projectsaturnstudios.com**.

Include what you found, the affected version, and steps to reproduce. Reports are read and
weighed for the release line in development; before 1.0 there is no response-time commitment.

## Security model

- Pixels and paths are handled by LVGL, in C, through ext-lvgl. This package parses nothing.
- A path goes to LVGL from the memory its outline gives, read by ext-lvgl at the outline's addresses. A glyph run's outline goes the same way, from the `PathMemory` the run answers.
- A glyph run's mask is read by LVGL where it lies, at the address its `GlyphMask` gives, for the width, height and stride it states; the engine trusts them, as the typesetter that placed the run made that memory. The `GlyphMask`, with its owner, is kept with the compiled picture for as long as the `LV_COLOR_FORMAT_A8` buffer header over it is. The engine opens no font file and reads no glyph from a font.
- An image's pixels are read by LVGL where they lie, at the address its `PixelMemory` gives, for the width, height and stride it states, and are never written: they are taken only premultiplied and in packed rows, where LVGL changes nothing. The engine trusts those, and the compiled picture keeps the `PixelMemory`, with its owner. The engine opens no image file.
- Memory a surface lends is drawn into only in a format `draws()` answers, at the surface's size, with rows no shorter than LVGL's for the width, at a non-zero address that is a multiple of 4; any other is refused before LVGL is handed it. The address itself is trusted, and the `PixelMemory`, with its owner, is kept for the frame's life.
- A frame's own memory, its 32-bit source and a group's buffer are LVGL's: allocated by LVGL, outside PHP's `memory_limit`, and freed by LVGL, the source and group buffers with the frame and its own memory when the last `PixelMemory` it gave goes. No pixel memory is a PHP string.
- A frame gives `PixelMemory` with the address of its pixels; a caller holding it can write anywhere in the frame. A request that says the frame holds its last draw is the asker's statement that nothing else wrote there.
