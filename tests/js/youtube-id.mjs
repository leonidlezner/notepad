// Driver of tests/YoutubeIdTest.php: input {url}, output youtubeId(url) or null.
import { youtubeId } from '../../public/static/notes/js/youtube.js';
import { readScenario } from './harness.mjs';

const { url } = await readScenario();
process.stdout.write(JSON.stringify(youtubeId(url) ?? null));
