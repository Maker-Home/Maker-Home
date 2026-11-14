package inky

// The waveform tables, sent with command 0x32. Each is 70 bytes: five rows of seven bytes, one row for
// each of LUT0 to LUT4, then seven groups of four phase lengths and a repeat count. In a row's byte, two
// bits give each phase of a group its voltage: 00 is VSS, 01 is VSH1, 10 is VSL and 11 is VSH2. A pixel
// takes its row from its two bits of RAM: LUT0 for black (red bit 0, black-and-white bit 0), LUT1 for
// white (0, 1), and LUT3 for red (1, 1). LUT4 is VCOM.
//
// The black and red tables are Pimoroni's own, from its library for this panel. Their first two groups
// flash the whole panel to shake the ink loose, and the groups after them set each pixel.

// blackTable draws black and white only. It runs three groups and is the faster of the two.
var blackTable = []byte{
	0b01001000, 0b10100000, 0b00010000, 0b00010000, 0b00010011, 0b00000000, 0b00000000,
	0b01001000, 0b10100000, 0b10000000, 0b00000000, 0b00000011, 0b00000000, 0b00000000,
	0b00000000, 0b00000000, 0b00000000, 0b00000000, 0b00000000, 0b00000000, 0b00000000,
	0b01001000, 0b10100101, 0b00000000, 0b10111011, 0b00000000, 0b00000000, 0b00000000,
	0b00000000, 0b00000000, 0b00000000, 0b00000000, 0b00000000, 0b00000000, 0b00000000,
	0x10, 0x04, 0x04, 0x04, 0x04,
	0x10, 0x04, 0x04, 0x04, 0x04,
	0x04, 0x08, 0x08, 0x10, 0x10,
	0x00, 0x00, 0x00, 0x00, 0x00,
	0x00, 0x00, 0x00, 0x00, 0x00,
	0x00, 0x00, 0x00, 0x00, 0x00,
	0x00, 0x00, 0x00, 0x00, 0x00,
}

// redTable draws red as well. Its long fourth group, at a low voltage, is what brings the red ink up.
var redTable = []byte{
	0b01001000, 0b10100000, 0b00010000, 0b00010000, 0b00010011, 0b00000000, 0b00000000,
	0b01001000, 0b10100000, 0b10000000, 0b00000000, 0b00000011, 0b00000000, 0b00000000,
	0b00000000, 0b00000000, 0b00000000, 0b00000000, 0b00000000, 0b00000000, 0b00000000,
	0b01001000, 0b10100101, 0b00000000, 0b10111011, 0b00000000, 0b00000000, 0b00000000,
	0b00000000, 0b00000000, 0b00000000, 0b00000000, 0b00000000, 0b00000000, 0b00000000,
	0x40, 0x0C, 0x20, 0x0C, 0x06,
	0x10, 0x08, 0x04, 0x04, 0x06,
	0x04, 0x08, 0x08, 0x10, 0x10,
	0x02, 0x02, 0x02, 0x40, 0x20,
	0x02, 0x02, 0x02, 0x02, 0x02,
	0x00, 0x00, 0x00, 0x00, 0x00,
	0x00, 0x00, 0x00, 0x00, 0x00,
}

// Quick draws. The black-and-white RAM holds the new picture, and the red RAM marks each pixel that
// stays as it is, red or not. So LUT0 is a pixel that turns black and LUT1 one that turns white, and
// each is driven with no flash. LUT2 and LUT3 are a pixel that stays, and are given no voltage at all:
// the controller's manual says LUT3 is the same as LUT2, and Pimoroni's tables use LUT3 and leave LUT2
// unused, so both are left at rest and either reading holds. The table cannot move red ink, so a quick
// draw never changes a red pixel.
//
// A pixel that turns white is driven twice as long as one that turns black: ink that has sat black for
// long is slow to leave, and with less the picture before showed through the white.
const (
	// quickFrames is how many frames one push lasts. A pixel that turns black has blackPushes pushes in
	// the first group; one that turns white has those and whitePushes more in the second. At the frame
	// rate set below, about 145 a second, the whole is about 1.7 seconds.
	quickFrames = 30
	blackPushes = 4
	whitePushes = 4
)

var quickTable = []byte{
	0b01000000, 0, 0, 0, 0, 0, 0,
	0b10000000, 0b10000000, 0, 0, 0, 0, 0,
	0, 0, 0, 0, 0, 0, 0,
	0, 0, 0, 0, 0, 0, 0,
	0, 0, 0, 0, 0, 0, 0,
	quickFrames, 0x00, 0x00, 0x00, blackPushes - 1,
	quickFrames, 0x00, 0x00, 0x00, whitePushes - 1,
	0x00, 0x00, 0x00, 0x00, 0x00,
	0x00, 0x00, 0x00, 0x00, 0x00,
	0x00, 0x00, 0x00, 0x00, 0x00,
	0x00, 0x00, 0x00, 0x00, 0x00,
	0x00, 0x00, 0x00, 0x00, 0x00,
}

// Return draws. On the way back from an answer to a screen that lasts, nobody is waiting, so the draw
// may take longer to clear the answer's text. Both tables leave LUT0, a pixel that turns black, as the
// quick table drives it, and give no voltage to a pixel that stays, red or not.
//
// shakenTable first shakes each pixel that turns white: three times a short push to black and a short
// push to white. It then drives it white as the quick table does. Ink that resists leaving a pixel is
// loosened by the pushes back and forth, which a longer push one way does not do. The shake adds 60
// frames, about 0.4 seconds.
const shakeFrames = 10

var shakenTable = []byte{
	0b01010000, 0b01000000, 0, 0, 0, 0, 0,
	0b01100000, 0b10000000, 0b10000000, 0, 0, 0, 0,
	0, 0, 0, 0, 0, 0, 0,
	0, 0, 0, 0, 0, 0, 0,
	0, 0, 0, 0, 0, 0, 0,
	shakeFrames, shakeFrames, 0x00, 0x00, 2,
	quickFrames, 0x00, 0x00, 0x00, blackPushes - 1,
	quickFrames, 0x00, 0x00, 0x00, whitePushes - 1,
	0x00, 0x00, 0x00, 0x00, 0x00,
	0x00, 0x00, 0x00, 0x00, 0x00,
	0x00, 0x00, 0x00, 0x00, 0x00,
	0x00, 0x00, 0x00, 0x00, 0x00,
}

// longerTable drives each pixel that turns white for one more group of the quick table's pushes, 360
// frames in all. It adds 120 frames, about 0.8 seconds.
var longerTable = []byte{
	0b01000000, 0, 0, 0, 0, 0, 0,
	0b10000000, 0b10000000, 0b10000000, 0, 0, 0, 0,
	0, 0, 0, 0, 0, 0, 0,
	0, 0, 0, 0, 0, 0, 0,
	0, 0, 0, 0, 0, 0, 0,
	quickFrames, 0x00, 0x00, 0x00, blackPushes - 1,
	quickFrames, 0x00, 0x00, 0x00, whitePushes - 1,
	quickFrames, 0x00, 0x00, 0x00, whitePushes - 1,
	0x00, 0x00, 0x00, 0x00, 0x00,
	0x00, 0x00, 0x00, 0x00, 0x00,
	0x00, 0x00, 0x00, 0x00, 0x00,
	0x00, 0x00, 0x00, 0x00, 0x00,
}
