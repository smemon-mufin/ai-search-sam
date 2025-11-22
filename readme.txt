AI Search WP
============

A minimal WordPress plugin that provides semantic AI search using OpenAI embeddings and chat completions.

Installation:
1. Upload the ai-search-wp folder to /wp-content/plugins/
2. Activate the plugin in WordPress admin.
3. Go to Settings -> AI Search and add your OpenAI API key.
4. Click "Index content now" to index published posts & pages.

Notes:
- This plugin stores embeddings in a custom DB table.
- Keep your OpenAI API key private.
- For production use, add caching, rate-limiting, batching, and error handling improvements.
