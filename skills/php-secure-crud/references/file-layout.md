Suggested layout under htdocs/<project>/:
  config/db.php        connection (PDO), reads credentials from one place
  api/<resource>.php   one JSON handler per table (list, create, update, delete)
  includes/helpers.php json_out(), clean(), csrf_token(), csrf_check()
  sql/schema.sql       CREATE TABLE statements and a few sample rows
  public/index.html    the page that calls the API with fetch()
Keep config and includes outside the public folder when the host allows it.
