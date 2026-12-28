"""Réduit le poids des PNG : palette de 256 couleurs.

Les couleurs de la charte sont imposées dans la palette : sans cela, le vert
du logo, qui couvre très peu de pixels, change de teinte.

Depuis la racine du dépôt : python docs/maquettes/source/outils/optimiser.py
Prérequis : Pillow.
"""
from pathlib import Path

from PIL import Image

CHARTE = "15803d 1f2937 4b5563 b45309 b91c1c f4f4f3 ffffff e5e5e3 efefed c9c9c5 eceae7 f7f6f4 d6d5d1 f0efec ededed 000000 767676 d9d9d9 16a34a 1e4e79 e4edf5 fdf0dd 8a3c06 fdecec dbe7f2 65a30d".split()
racine = Path(__file__).resolve().parents[2]
for f in sorted(racine.glob("**/*.png")):
    image = Image.open(f)
    if image.mode == "P":
        continue
    image = image.convert("RGB")
    charte = [tuple(bytes.fromhex(c)) for c in CHARTE]
    brut = image.quantize(colors=200, method=Image.Quantize.MEDIANCUT).getpalette()[:200 * 3]
    # Une teinte trop proche d'une couleur de la charte la remplacerait : on l'écarte.
    adaptee = [c for c in zip(brut[::3], brut[1::3], brut[2::3])
               if all(max(abs(x - y) for x, y in zip(c, r)) > 12 for r in charte)]
    couleurs = charte + adaptee
    couleurs += [charte[0]] * (256 - len(couleurs))
    palette = Image.new("P", (1, 1))
    palette.putpalette([v for c in couleurs for v in c])
    image.quantize(palette=palette, dither=Image.Dither.NONE).save(f, optimize=True)
    print(f"{f.relative_to(racine)} : {f.stat().st_size // 1024} Ko")
