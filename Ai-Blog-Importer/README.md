# AI Blog Importer (WordPress Plugin)

A lightweight WordPress plugin that generates structured blog posts (title, HTML body content, and tags) from a user-provided topic using **Google Gemini**, **OpenAI (ChatGPT)**, or **Anthropic (Claude)** and automatically inserts them into WordPress as either a **Draft** or **Published** post.

## Requirements
- WordPress 6.0+
- PHP 7.4+
- An API key from Google Gemini, OpenAI, or Anthropic

## Installation
1. Upload `ai-blog-importer.zip` via **WordPress Admin → Plugins → Add New → Upload Plugin**, or unzip and copy the `ai-blog-importer` folder into `wp-content/plugins/`.
2. Go to **WordPress Admin → Plugins** and click **Activate** on **AI Blog Importer**.

## Usage
1. In the WordPress Admin sidebar, click **AI Blog Importer**.
2. Under **1. API Configuration**:
   - Select your **AI Provider** (Google Gemini, OpenAI (ChatGPT), or Anthropic (Claude)).
   - Paste your **AI API Key**.
   - Click **Save API Settings**.
3. Under **2. Generate & Import Blog Post**:
   - Enter a **Blog Topic** (e.g., *"5 Practical Ways to Speed Up a WordPress Site"*).
   - Select **Save as Draft** or **Publish Immediately**.
   - Click **Generate & Save Post**.
4. Once complete, an admin notice will appear with direct links to **Edit** or **View** the newly created WordPress post.

## Prompt Design Explanation
To make AI-generated content reliable across multiple AI providers for automated CMS publishing, the prompt architecture separates **role/formatting rules**, **task instructions**, and **strict JSON output constraints**:

1. **System Instruction (Role, HTML Hygiene & Schema):**
   - Assigns the model the role of an expert blog writer and SEO editor.
   - Restricts markup to semantic body tags (`<h2>`, `<h3>`, `<p>`, `<ul>`, `<li>`, `<strong>`) and forbids `<h1>`, `<html>`, or `<body>` wrappers so WordPress themes render `post_title` cleanly as the single `<h1>`.
   - Enforces a strict JSON response containing `title` (string), `content` (HTML string), and `tags` (array of 3–5 strings) without markdown code fences.

2. **User Prompt (Scope & Length Control):**
   - Injects the sanitized user topic into a bounded instruction requesting 400–600 words and 3–5 concise tags to prevent bloated posts and noisy taxonomies.

3. **Provider-Agnostic Parsing:**
   - The plugin routes requests using native WordPress `wp_remote_post()` to Gemini (`gemini-3.5-flash-lite`), OpenAI (`gpt-4o-mini`), or Claude (`claude-3-5-haiku-latest`) REST APIs, strips any accidental markdown fences from the response, and maps the parsed JSON directly into `wp_insert_post()` (`post_title`, `post_content`, `tags_input`).
