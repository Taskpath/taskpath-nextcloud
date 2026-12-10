import { createApp } from 'vue'
import RulesEditor from './components/RulesEditor.vue'

// The admin page's "What Taskpath learned" (0057): the same editor as on the Taskpath page.
const mount = document.getElementById('taskpath-rules')
if (mount) createApp(RulesEditor).mount(mount)
