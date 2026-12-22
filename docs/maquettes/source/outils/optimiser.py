"""Réduit le poids des PNG des maquettes.

Les maquettes sont faites d'aplats : une palette de 256 couleurs suffit,
et le fichier pèse environ trois fois moins qu'en couleurs vraies.
Lancer depuis la racine du dépôt : python docs/maquettes/source/outils/optimiser.py
Prérequis : Pillow (pip install pillow).
"""
from pathlib import Path

from PIL import Image

racine = Path(__file__).resolve().parents[2]
fichiers = sorted(racine.glob("mockups/*.png")) + sorted(racine.glob("wireframes/*.png")) + sorted(racine.glob("enchainement-*.png"))

for f in fichiers:
    avant = f.stat().st_size
    image = Image.open(f).convert("RGB")
    image.quantize(colors=256, method=Image.Quantize.MEDIANCUT, dither=Image.Dither.NONE).save(f, optimize=True)
    print(f"{f.relative_to(racine)} : {avant // 1024} Ko -> {f.stat().st_size // 1024} Ko")
