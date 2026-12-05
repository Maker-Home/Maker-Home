# The e-paper panel

How long the Inky wHAT is busy for each kind of draw:

| Draw | Busy for |
|---|---|
| With red, the whole panel flashing | 27.5 s |
| Black and white, flashing | 6.3 s |
| Quick, only the black and white pixels that change | 1.8 s |

Add about a second to each for the reset and the picture. Quick draws happen only when no red pixel changes, and they leave a faint trace that a full draw clears after `quietSeconds` of quiet or `quickDraws` quick ones in a row. `"colours": "blackAndWhite"` makes every full draw the fast kind.

On the way back from an answer to a screen that lasts, nobody is waiting, so the panel's `clearOnReturn` clears the answer's text more thoroughly. The draw that shows an answer is never slowed.

| `clearOnReturn` | What it does to each pixel that turns white | Busy for |
|---|---|---|
| `shake`, the default | Pushes it black and white three times, then drives it white | 2.2 s |
| `longer` | Drives it white half as long again | 2.6 s |
| `twice` | Turns it white in one quick draw, then drives it white again as the screen is drawn in a second | 3.6 s |
| `none` | Drives it white as any quick draw does | 1.8 s |

Stop the reader before running `panelBench`, which times your own panel. [`README.md`](README.md) says where the panel's manual and waveforms come from.
