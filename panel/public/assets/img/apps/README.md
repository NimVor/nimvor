# Application tiles

`<slug>.png` is the 192 × 192 tile of each application in the installer (Website → Applications). They are the same tiles as the NimVor
website's catalogue (now kept in the nimvor-site repository): a project's mark from Simple Icons (CC0) or devicon (MIT) on a light tile, or
the software's initials on the site's gradient. The marks and names belong to their projects and owners; they are shown only to identify
the software and say nothing about endorsement.

Screenshots of an application are shown in the details window when files are placed in `shots/<slug>/` (`1.jpg`, `2.png`, `3.webp`, …;
shown in name order). Without them the window shows the tile on a gradient.

Screenshots can be captured from a demo installation with `node scripts/capture-app-shots.js <slug>=<https://demo-url> --paths /,/login`.
