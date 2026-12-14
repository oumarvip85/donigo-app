# Livreur DoniGo sur scooter, vue du dessus (avant vers le haut), dessin original.
import sys
from PIL import Image, ImageDraw, ImageFilter
S = 1344  # supersampling (8x de 168)
k = S / 168

def L(): return Image.new('RGBA', (S, S), (0, 0, 0, 0))
def box(x0, y0, x1, y1): return [x0 * k, y0 * k, x1 * k, y1 * k]
img = L()

def paste(layer, blur=0):
    global img
    if blur: layer = layer.filter(ImageFilter.GaussianBlur(blur * k))
    img = Image.alpha_composite(img, layer)

def shape(fn, fill, blur=0):
    l = L(); d = ImageDraw.Draw(l); fn(d, fill); paste(l, blur)

def shaded(fn, base, light, dark, lx=-3, ly=-4):
    """forme avec ombre interne et reflet, limitée à la forme"""
    m = Image.new('L', (S, S), 0); fn(ImageDraw.Draw(m), 255)
    l = Image.new('RGBA', (S, S), base)
    # assombrissement des bords
    e = m.filter(ImageFilter.GaussianBlur(5 * k))
    sh = Image.new('RGBA', (S, S), dark); inv = Image.eval(e, lambda v: 255 - v)
    l = Image.composite(sh, l, inv.point(lambda v: min(255, v * 2)))
    # reflet décalé
    hm = Image.new('L', (S, S), 0); fn(ImageDraw.Draw(hm), 255)
    hm = hm.transform(hm.size, Image.AFFINE, (1.18, 0, -lx * k - 0.09 * S, 0, 1.18, -ly * k - 0.09 * S)).filter(ImageFilter.GaussianBlur(7 * k))
    hi = Image.new('RGBA', (S, S), light)
    l = Image.composite(hi, l, hm.point(lambda v: int(v * .55)))
    out = L(); out.paste(l, (0, 0), m); paste(out)

PINK, PINK_L, PINK_D = (232, 64, 145, 255), (255, 150, 200, 255), (150, 25, 90, 255)
PURP, PURP_L, PURP_D = (84, 52, 200, 255), (140, 115, 240, 255), (40, 22, 120, 255)
BLACK, BLACK_L, BLACK_D = (45, 45, 52, 255), (110, 110, 122, 255), (15, 15, 18, 255)
YEL, YEL_L, YEL_D = (228, 205, 115, 255), (250, 238, 170, 255), (170, 140, 60, 255)
SKIN, SKIN_L, SKIN_D = (238, 205, 170, 255), (255, 232, 210, 255), (190, 150, 115, 255)

# ombre portée
shape(lambda d, f: d.rounded_rectangle(box(56, 22, 116, 160), 30 * k, fill=f), (0, 0, 0, 90), 6)
# pneus
shaded(lambda d, f: d.rounded_rectangle(box(77, 6, 91, 34), 6 * k, fill=f), BLACK, BLACK_L, BLACK_D)
shaded(lambda d, f: d.rounded_rectangle(box(76, 138, 92, 162), 6 * k, fill=f), BLACK, BLACK_L, BLACK_D)
# carénage arrière + plancher (noir) + carénage avant arrondi
shaded(lambda d, f: d.rounded_rectangle(box(66, 104, 102, 150), 16 * k, fill=f), PINK, PINK_L, PINK_D)
shaded(lambda d, f: d.rounded_rectangle(box(54, 56, 114, 112), 16 * k, fill=f), BLACK, BLACK_L, BLACK_D)
shaded(lambda d, f: d.rounded_rectangle(box(70, 14, 98, 58), 13 * k, fill=f), PINK, PINK_L, PINK_D)
shaded(lambda d, f: d.rounded_rectangle(box(73, 44, 95, 50), 3 * k, fill=f), (60, 70, 95, 255), (150, 170, 210, 255), (25, 25, 40, 255))
# phare
shape(lambda d, f: d.rounded_rectangle(box(77, 15, 91, 21), 3 * k, fill=f), (205, 248, 255, 255))
shape(lambda d, f: d.ellipse(box(70, 2, 98, 24), fill=f), (210, 250, 255, 110), 4)
# guidon + rétroviseurs
shaded(lambda d, f: d.rounded_rectangle(box(52, 48, 116, 54), 3 * k, fill=f), BLACK, BLACK_L, BLACK_D)
for x in (49, 111):
    shaded(lambda d, f, x=x: d.ellipse(box(x, 40, x + 8, 48), fill=f), BLACK, BLACK_L, BLACK_D)
# jambes (pantalon violet) + chaussures sur le plancher
for x0, x1 in ((53, 66), (102, 115)):
    shaded(lambda d, f, x0=x0, x1=x1: d.rounded_rectangle(box(x0 + 3, 70, x1 - 3 + 0, 100), 6 * k, fill=f), PURP, PURP_L, PURP_D)
    shaded(lambda d, f, x0=x0, x1=x1: d.rounded_rectangle(box(x0 + 1, 58, x1 - 1, 72), 5 * k, fill=f), (220, 220, 228, 255), (255, 255, 255, 255), (150, 150, 160, 255))
# caisse jaune (derrière le livreur)
shape(lambda d, f: d.rounded_rectangle(box(55, 106, 113, 154), 6 * k, fill=f), (0, 0, 0, 70), 3)
shaded(lambda d, f: d.rounded_rectangle(box(57, 104, 111, 150), 5 * k, fill=f), YEL, YEL_L, YEL_D)
shape(lambda d, f: d.rectangle(box(80, 104, 88, 150), fill=f), (245, 240, 220, 230))
shape(lambda d, f: d.line([(57 * k, 127 * k), (111 * k, 127 * k)], fill=f, width=int(1.2 * k)), (170, 140, 60, 160))
# buste (blouson rose)
shaded(lambda d, f: d.ellipse(box(64, 72, 104, 106), fill=f), PINK, PINK_L, PINK_D)
# bras (épaule -> main sur le guidon)
for sx, hx in ((72, 63), (96, 105)):
    l = L(); d = ImageDraw.Draw(l)
    shaded(lambda d, f, sx=sx, hx=hx: (d.line([(sx * k, 82 * k), (hx * k, 54 * k)], fill=f, width=int(9 * k)), d.ellipse(box(sx - 4.5, 77.5, sx + 4.5, 86.5), fill=f), d.ellipse(box(hx - 4.5, 49.5, hx + 4.5, 58.5), fill=f)), PINK, PINK_L, PINK_D)
for x in (58, 100):
    shaded(lambda d, f, x=x: d.ellipse(box(x, 45, x + 10, 56), fill=f), SKIN, SKIN_L, SKIN_D)
# casque rose, visière violette à l'avant
shaded(lambda d, f: d.ellipse(box(69, 62, 99, 94), fill=f), PINK, PINK_L, PINK_D)
shaded(lambda d, f: d.chord(box(71, 62, 97, 86), 205, 335, fill=f), PURP, PURP_L, PURP_D)
shape(lambda d, f: d.ellipse(box(76, 70, 86, 80), fill=f), (255, 200, 230, 120), 2)

out = sys.argv[1]
for sz, p in ((168, '3.0x/'), (112, '2.0x/'), (56, '')):
    img.resize((sz, sz), Image.LANCZOS).save(f'{out}/{p}moto_top_3d.png')
img.resize((512, 512), Image.LANCZOS).save(f'{out}/../preview.png') if len(sys.argv) > 2 else None
