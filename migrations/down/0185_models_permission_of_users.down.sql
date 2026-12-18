UPDATE roles SET permissions = array_remove(permissions, 'models') WHERE name = 'user';
