# Ashen Horde source

- `index.html` is the readable source (edit this one).
- `build.py` minifies it (needs node + terser) into `dist.html` (with the `window.__horda` test hook, for automated tests) and `dist.prod.html` (no hook, this is what gets published as `../index.html`).
- Everything between `//TESTHOOK-BEGIN` and `//TESTHOOK-END` is removed from the production build.
