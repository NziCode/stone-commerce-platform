"""Generate wholly synthetic quarry and stone imagery as WebP."""
from math import cos, sin
from pathlib import Path
from random import Random

from PIL import Image, ImageDraw, ImageFilter

out = Path(__file__).resolve().parents[1] / "apps/storefront/public/media"
out.mkdir(parents=True, exist_ok=True)
rng = Random(31)

def grain(image):
    noise = Image.effect_noise(image.size, 27).convert("RGB")
    return Image.blend(image, noise, 0.16)

def quarry():
    w, h = 960, 720
    img = Image.new("RGB", (w, h))
    draw = ImageDraw.Draw(img)
    for y in range(h):
        color = tuple(int(a+(b-a)*y/h) for a,b in zip((180,204,194),(226,203,161)))
        draw.line((0,y,w,y), fill=color)
    draw.ellipse((645,58,760,173), fill=(240,216,157))
    draw.polygon([(0,392),(218,219),(339,344),(565,199),(799,342),(960,287),(960,720),(0,720)], fill=(110,125,101))
    palette = [(172,149,108),(184,163,126),(115,110,88),(156,135,103),(192,173,136),(120,107,82)]
    for i, color in enumerate(palette):
        x = i * 75 - 75
        y = 321 + i * 57
        draw.polygon([(0,y+73),(x+270,y-12),(x+455,y+10),(960,y-27),(960,720),(0,720)], fill=color)
        for k in range(13):
            y1=y+3*k
            draw.line([(max(0,x+135),y1+51),(x+280,y1),(x+455,y1+12),(960,y1-25)],fill=tuple(max(0,c-rng.randint(10,26)) for c in color),width=rng.randint(1,3))
    for _ in range(950):
        x,y=rng.randrange(w),rng.randrange(420,h)
        radius=rng.randint(1,4)
        draw.ellipse((x,y,x+radius,y+radius),fill=rng.choice(palette))
    return grain(img.filter(ImageFilter.GaussianBlur(0.55)))

def block(base):
    img=Image.new("RGB",(640,400),(218,222,210))
    d=ImageDraw.Draw(img)
    d.rectangle((0,266,640,400),fill=(191,192,178))
    d.ellipse((71,289,600,367), fill=(163,161,145))
    d.polygon([(94,127),(355,54),(567,116),(300,178)],fill=tuple(min(255,c+33) for c in base))
    d.polygon([(300,178),(567,116),(569,284),(300,342)],fill=tuple(max(0,c-22) for c in base))
    d.polygon([(94,127),(300,178),(300,342),(94,286)],fill=base)
    for row in range(23):
        y=138+row*6
        points=[(x,y+(x-95)*.25+3*sin(x/32+row)+2*cos(x/13+row)) for x in range(96,299,4)]
        d.line(points, fill=tuple(max(0,c-rng.randint(8,33)) for c in base),width=rng.randint(1,2))
    for row in range(24):
        y=183+row*6
        d.line([(x,y-(x-300)*.23+2*sin(x/19+row)) for x in range(301,565,4)],fill=tuple(max(0,c-rng.randint(28,48)) for c in base),width=1)
    return grain(img)

hero=quarry()
for size in (480,960):
    hero.resize((size,size*3//4), Image.Resampling.LANCZOS).save(out/f"quarry-{size}.webp",quality=78,method=6)
for index,base in enumerate(((157,133,98),(154,164,162),(180,149,108)),1):
    image=block(base)
    for size in (320,640):
        image.resize((size,size*5//8), Image.Resampling.LANCZOS).save(out/f"stone-{index}-{size}.webp",quality=74,method=6)
mark=Image.new("RGBA",(68,68))
d=ImageDraw.Draw(mark)
d.rounded_rectangle((1,1,67,67),radius=12,fill="#224a3f")
d.polygon([(13,35),(36,17),(56,31),(33,49)],fill="#d8c29a")
d.polygon([(13,35),(33,49),(33,56),(13,42)],fill="#ad966b")
d.polygon([(33,49),(56,31),(56,38),(33,56)],fill="#ead6ad")
mark.resize((34,34),Image.Resampling.LANCZOS).save(out/"mark.png")
