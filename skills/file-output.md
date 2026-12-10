---
id: file-output
name: Separate files
description: The AI adds code files to the download package as real files
stages: frontend, backend
actions: add_file
default: off
group: Build
icon: file-earmark-code
---
When a piece of code belongs in its own file (a PHP handler, a stylesheet, a config sample, a SQL schema), call the add_file function with the relative path in path and the complete file in content. Use one call per file and never use paths with .. or a leading slash.
Still explain in your normal answer what each file does. If you cannot call functions, put each file in its own code block whose first line is a comment such as // file: api/orders.php.
