#!/usr/bin/env python3
"""Turn the AI sprite sheets (resources/sprites/sheet.png, sheet2.png, sheet3.png, fish.png, made with NanoGPT from the banner) into public/js/sprites.js:
one string per row, one character per pixel, in the 32-colour PICO-8 palette (16 base + 16 "secret" colours).

The AI draws "pixels" about 6 px wide but not on an exact grid, so each sprite is cut out by its box, divided into blocks of
F px, and each block takes the most common palette colour of its centre (its edges straddle the AI's soft pixel borders).

Usage (needs Pillow): python3 bin/sprites.py
"""
import shutil
import subprocess
import sys
from collections import Counter
from PIL import Image

F = 8  # sheet px per game px

# palette: the scene's colour keys; base 16 as before, then 0-9 A-F for the secret 16
KEYS = "knpgodlwryYGbvis0123456789ABCDEF"
PAL = ["#000000", "#1d2b53", "#7e2553", "#008751", "#ab5236", "#5f574f", "#c2c3c7", "#fff1e8",
       "#ff004d", "#ffa300", "#ffec27", "#00e436", "#29adff", "#83769c", "#ff77a8", "#ffccaa",
       "#291814", "#111d35", "#422136", "#125359", "#742f29", "#49333b", "#a28879", "#f3ef7d",
       "#be1250", "#ff6c24", "#a8e72e", "#00b543", "#065ab5", "#754665", "#ff6e59", "#ff9d81"]
RGB = [tuple(int(h[i:i + 2], 16) for i in (1, 3, 5)) for h in PAL]
# boxes on the 1536x864 sheet
BOXES = {
    "ung": (92, 471, 259, 602), "giun": (352, 517, 554, 598), "tep": (643, 498, 817, 605), "de": (894, 479, 1133, 605),
    "than": (1309, 468, 1440, 612),
    "rest": (62, 656, 262, 825), "wait": (338, 651, 483, 826), "pull": (595, 661, 783, 826),
    "weed": (977, 645, 1100, 822), "rock": (1146, 717, 1285, 818), "cloud": (1336, 729, 1491, 809),
}
# fish.png: the fish redrawn small by the AI itself (a 20x10 perch, a 28x14 dragon, ~12 px per pixel); *2 = the second swim frame
FISH = {
    "ro": (77, 232, 322, 367), "chep": (441, 232, 677, 370), "hoi": (800, 238, 1061, 367), "rong": (1136, 204, 1472, 367),
    "ro2": (77, 488, 330, 621), "chep2": (441, 490, 672, 627), "hoi2": (800, 496, 1061, 626), "rong2": (1145, 481, 1484, 638),
}
F_FISH = 12
MIRROR = {"ro2"}  # the AI drew this frame facing left: flipped so every fish faces right
# sheet2: the pier, the bobber, the crab's two leg frames, the clam shut and open; (box, F) since each needs its own scale
BOXES2 = {
    "pier": ((131, 85, 1266, 333), 8), "bobber": ((279, 380, 387, 592), 22),
    "crab": ((548, 393, 823, 593), 16), "crab2": ((967, 392, 1241, 592), 16),
    "clam": ((480, 673, 703, 810), 16), "clamOpen": ((793, 633, 999, 818), 16),
}
# sheet3: on the pier next to the angler (bucket, bucket with a fish tail, tackle box), and a 4-frame water splash
BOXES3 = {
    "bucket": ((256, 237, 447, 425), 19), "bucketFish": ((675, 155, 884, 425), 19), "tackle": ((1051, 235, 1322, 422), 19),
    "splash1": ((108, 653, 308, 794), 14), "splash2": ((430, 548, 685, 799), 14),
    "splash3": ((789, 610, 1118, 799), 14), "splash4": ((1246, 629, 1424, 799), 14),
}
# catch.png: the big portraits for the catch dialog, column ranges on the sheet; saved as PNGs on the AI's own ~6 px grid.
# Alpha is cut hard: the AI wraps each portrait in a faint haze that shows as a grey box.
PORTRAITS = {"ro": (28, 288), "chep": (321, 588), "hoi": (638, 900), "rong": (926, 1241), "ung": (1263, 1502)}
PORTRAIT_F = 6
ANGLER = ("rest", "wait", "pull")


def near(c):
    return min(range(32), key=lambda i: (RGB[i][0] - c[0]) ** 2 * 3 + (RGB[i][1] - c[1]) ** 2 * 4 + (RGB[i][2] - c[2]) ** 2 * 2)


def pixelate(img, box, f=F):
    c = img.crop(box)
    W, H = c.size
    px = c.load()
    w, h = max(1, round(W / f)), max(1, round(H / f))
    rows = []
    for j in range(h):
        row = ""
        for i in range(w):
            x0, x1 = int(i * W / w), max(int(i * W / w) + 1, int((i + 1) * W / w))
            y0, y1 = int(j * H / h), max(int(j * H / h) + 1, int((j + 1) * H / h))
            mx, my = (x1 - x0) // 4, (y1 - y0) // 4
            cnt, opaque, tot = Counter(), 0, 0
            for y in range(y0 + my, y1 - my):
                for x in range(x0 + mx, x1 - mx):
                    p = px[x, y]
                    tot += 1
                    if p[3] > 128:
                        opaque += 1
                        cnt[near(p)] += 1
            row += KEYS[cnt.most_common(1)[0][0]] if opaque * 2 > tot else "."
        rows.append(row)
    # drop empty rows and columns left by the box
    rows = [r for r in rows if r.strip(".")]
    left = min(len(r) - len(r.lstrip(".")) for r in rows)
    right = max(len(r.rstrip(".")) for r in rows)
    return [r[left:right] for r in rows]


def tip(rows):
    """The rod tip of an angler pose: the highest pixel in the right 40% of the sprite."""
    w = len(rows[0])
    for j, r in enumerate(rows):
        for i in range(w - 1, int(w * 0.6) - 1, -1):
            if r[i] != ".":
                return [i, j]


def portraits(src="resources/sprites/catch.png", out="public/img/catch"):
    """Each portrait cut to its box, sampled at block centres, alpha made 0 or 255."""
    import os
    os.makedirs(out, exist_ok=True)
    img = Image.open(src).convert("RGBA")
    for name, (x0, x1) in PORTRAITS.items():
        c = img.crop((x0, 0, x1, img.height))
        solid = c.getchannel("A").point(lambda v: 255 if v > 245 else 0)
        c.putalpha(solid)
        c = c.crop(solid.getbbox())
        w, h = round(c.width / PORTRAIT_F), round(c.height / PORTRAIT_F)
        f = PORTRAIT_F / 2  # sample each block's centre, not its corner
        small = c.transform((w, h), Image.AFFINE, (c.width / w, 0, f, 0, c.height / h, f), Image.NEAREST)
        small.save(f"{out}/{name}.png", optimize=True)
        print(f"{out}/{name}.png {w}x{h}")


def main():
    out = "public/js/sprites.js"
    img = Image.open("resources/sprites/sheet.png").convert("RGBA")
    img2 = Image.open("resources/sprites/sheet2.png").convert("RGBA")
    img3 = Image.open("resources/sprites/sheet3.png").convert("RGBA")
    imgf = Image.open("resources/sprites/fish.png").convert("RGBA")
    lines = ["// Generated by bin/sprites.py from resources/sprites/sheet*.png: do not edit by hand.",
             "// One string per row, one palette key per pixel, '.' = transparent.",
             "export const PAL = {" + ", ".join(f'"{k}": "{c}"' for k, c in zip(KEYS, PAL)) + "};",
             "export const SPR = {"]
    jobs = [(n, imgf, b, F_FISH) for n, b in FISH.items()] + [(n, img, b, F) for n, b in BOXES.items()] + [(n, img2, b, f) for n, (b, f) in BOXES2.items()] \
        + [(n, img3, b, f) for n, (b, f) in BOXES3.items()]
    jobs.append(("ungSmall", img, BOXES["ung"], 12))  # the boot lying on the pond's bottom: smaller than the one reeled in
    for name, im, box, f in jobs:
        rows = pixelate(im, box, f)
        if name in MIRROR:
            rows = [r[::-1] for r in rows]
        extra = f", tip: {tip(rows)}" if name in ANGLER else ""
        lines.append(f"  {name}: {{ rows: [\n" + "".join(f'    "{r}",\n' for r in rows) + f"  ]{extra} }},")
    lines.append("};")
    open(out, "w").write("\n".join(lines) + "\n")
    print(f"{out}: {len(jobs)} sprites")
    portraits()
    brand()


# logo2.png: the wordmark with an Ergo coin and a rod; logo.png: the first wordmark and two square icons (bobber, fish). The AI's grid drifts here, so these are resized smoothly
# from the big drawing instead of snapped to pixels.
LOGO = (101, 219, 1469, 663)  # on logo2.png: the wordmark with the Ergo coin and the rod
BOBBER = (456, 490, 699, 744)
NAVY = (29, 43, 83, 255)


def brand():
    img = Image.open("resources/sprites/logo.png").convert("RGBA")
    logo = Image.open("resources/sprites/logo2.png").convert("RGBA").crop(LOGO)
    logo.resize((900, round(900 * logo.height / logo.width)), Image.LANCZOS).save("public/img/logo.png")
    bob = img.crop(BOBBER)
    side = max(bob.size)
    for size, pad, bg in ((32, 0.04, None), (180, 0.14, NAVY), (192, 0.14, NAVY), (512, 0.22, NAVY)):
        # opaque icons for phones (iOS paints transparency black); the big one leaves the maskable safe zone
        sq = Image.new("RGBA", (round(side * (1 + 2 * pad)),) * 2, bg or (0, 0, 0, 0))
        sq.alpha_composite(bob, ((sq.width - bob.width) // 2, (sq.height - bob.height) // 2))
        sq.resize((size, size), Image.LANCZOS).save(f"public/img/icon-{size}.png")
    out = ["public/img/logo.png"] + [f"public/img/icon-{n}.png" for n in (32, 180, 192, 512)]
    # compressed here, or every run rewrites them 2-3x bigger (and git sees them changed)
    if shutil.which("pngquant"):
        subprocess.run(["pngquant", "--force", "--ext", ".png", "--quality", "80-95", *out], check=True)
    print(", ".join(out))


if __name__ == "__main__":
    main()
