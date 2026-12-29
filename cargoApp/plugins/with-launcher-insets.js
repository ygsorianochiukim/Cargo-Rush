const { withFinalizedMod } = require('expo/config-plugins');
const { writeFile } = require('node:fs/promises');
const path = require('node:path');

// The supplied icon fills 77% of its canvas. Inside Android's 108 dp adaptive
// layer, 14% insets keep both arrow tips inside the 66 dp safe circle.
// Themed icons use a silhouette because the original PNG has a white background.
const launcher = `<?xml version="1.0" encoding="utf-8"?>
<adaptive-icon xmlns:android="http://schemas.android.com/apk/res/android">
  <background android:drawable="@color/iconBackground"/>
  <foreground>
    <inset android:inset="14%" android:drawable="@mipmap/ic_launcher_foreground"/>
  </foreground>
  <monochrome>
    <inset android:inset="14%">
      <vector android:width="108dp" android:height="108dp"
          android:viewportWidth="512" android:viewportHeight="512">
        <path android:fillColor="#FF000000"
            android:pathData="M61,261 L137,145 235,144 236,118 287,167 219,216 230,186 163,186 120,261 199,262 275,265 203,275 287,279 197,291 273,296 200,307 90,307 Z
                              M248,204 L309,197 424,197 454,246 387,360 287,360 285,391 229,338 303,285 295,315 359,315 400,240 312,239 240,236 309,225 234,219 310,210 Z"/>
      </vector>
    </inset>
  </monochrome>
</adaptive-icon>
`;

module.exports = function withLauncherInsets(config) {
  return withFinalizedMod(config, ['android', async (mod) => {
    const dir = path.join(mod.modRequest.platformProjectRoot, 'app/src/main/res/mipmap-anydpi-v26');
    for (const file of ['ic_launcher.xml', 'ic_launcher_round.xml']) {
      await writeFile(path.join(dir, file), launcher);
    }
    return mod;
  }]);
};
