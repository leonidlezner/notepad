"""A tiny stand-in for the Django ORM calls used by test_ui.py.

Backed by PyMySQL against the MySQL test database that the PHP app uses.
Only the subset the UI tests need is implemented:

    User.objects.create_user(name, password=)     -> User (.pk, .id, .username)
    Folder.objects.create(owner=, name=, parent=)
    Note.objects.create(owner=, title=, body=, folder=)
    Model.objects.get(**lookups) / .filter(**lookups) / .count() / .exists()
    Model.objects.values_list(field, flat=True)   (also on querysets)
    instance.save() (UPDATE with updated_at bump), .delete(), .refresh_from_db()
    equality and hashing by (model, id)

Foreign keys (`owner`, `folder`, `parent`) resolve lazily to model instances or
None, like Django. Ids are uuid.UUID objects stored as CHAR(36). Timestamps are
DATETIME(6) written in UTC.
"""

import datetime
import os
import subprocess
import uuid

import pymysql

TESTS_UI_DIR = os.path.dirname(os.path.abspath(__file__))
PROJECT_ROOT = os.path.dirname(TESTS_UI_DIR)


def db_config():
    """Same defaults as .env.example; env vars win."""
    return {
        'host': os.environ.get('DB_HOST', '127.0.0.1'),
        'port': int(os.environ.get('DB_PORT', '3307')),
        'user': os.environ.get('DB_USER', 'notebook'),
        'password': os.environ.get('DB_PASS', 'notebook'),
        'database': os.environ.get('DB_TEST_NAME', 'notebook_test'),
    }


_connection = None


def connection():
    """One shared autocommit connection per process."""
    global _connection
    if _connection is None or not _connection.open:
        _connection = pymysql.connect(
            charset='utf8mb4',
            autocommit=True,
            init_command="SET time_zone = '+00:00'",
            **db_config(),
        )
    return _connection


def execute(sql, params=()):
    with connection().cursor() as cur:
        cur.execute(sql, params)
        return cur.fetchall()


def now_utc():
    return datetime.datetime.now(datetime.UTC).replace(tzinfo=None)


def truncate_all():
    """Empties every app table (keeps schema_migrations) with FK checks off."""
    conn = connection()
    with conn.cursor() as cur:
        cur.execute('SET FOREIGN_KEY_CHECKS = 0')
        try:
            cur.execute(
                'SELECT table_name FROM information_schema.tables '
                "WHERE table_schema = DATABASE() AND table_name <> 'schema_migrations'"
            )
            for (table,) in cur.fetchall():
                cur.execute(f'TRUNCATE TABLE `{table}`')
        finally:
            cur.execute('SET FOREIGN_KEY_CHECKS = 1')


def create_user_via_php(username, password, php_bin=None):
    """Creates the user with bin/create-user.php so the password hash matches the app."""
    env = dict(os.environ)
    env['DB_NAME'] = db_config()['database']
    result = subprocess.run(
        [php_bin or os.environ.get('PHP_BIN', 'php'),
         os.path.join(PROJECT_ROOT, 'bin', 'create-user.php'),
         username, '--password-stdin'],
        input=(password + '\n').encode(),
        capture_output=True,
        env=env,
        cwd=PROJECT_ROOT,
        check=False,
    )
    if result.returncode != 0:
        raise RuntimeError(f'create-user.php failed: {result.stderr.decode(errors="replace")}')
    return int(execute('SELECT id FROM users WHERE username = %s', (username,))[0][0])


class DoesNotExist(Exception):
    pass


def _to_id(value):
    """Accepts a model instance, User, UUID, str, int or None and returns the stored form."""
    if value is None:
        return None
    if isinstance(value, Model):
        return str(value.id)
    if isinstance(value, User):
        return value.id  # users use integer ids
    if isinstance(value, uuid.UUID):
        return str(value)
    return value


class QuerySet:
    def __init__(self, model, lookups):
        self.model = model
        self.lookups = dict(lookups)

    def filter(self, **lookups):
        merged = dict(self.lookups)
        merged.update(lookups)
        return QuerySet(self.model, merged)

    def _where(self):
        clauses, params = [], []
        for key, value in self.lookups.items():
            column = self.model._column_for(key)
            if key == 'pk':
                key = 'id'
            value = _to_id(value) if column.endswith('_id') or key == 'id' else value
            if value is None:
                clauses.append(f'`{column}` IS NULL')
            else:
                clauses.append(f'`{column}` = %s')
                params.append(value)
        where = (' WHERE ' + ' AND '.join(clauses)) if clauses else ''
        return where, params

    def _rows(self):
        where, params = self._where()
        cols = ', '.join(f'`{c}`' for c in self.model._columns)
        sql = f'SELECT {cols} FROM `{self.model._table}`{where} ORDER BY {self.model._ordering}'
        return [self.model._from_row(row) for row in execute(sql, params)]

    def __iter__(self):
        return iter(self._rows())

    def __len__(self):
        return self.count()

    def count(self):
        where, params = self._where()
        return execute(f'SELECT COUNT(*) FROM `{self.model._table}`{where}', params)[0][0]

    def exists(self):
        return self.count() > 0

    def get(self):
        rows = self._rows()
        if len(rows) != 1:
            raise self.model.DoesNotExist(
                f'{self.model.__name__} matching {self.lookups} returned {len(rows)} objects'
            )
        return rows[0]

    def values_list(self, *fields, flat=False):
        rows = self._rows()
        if flat:
            return [getattr(row, fields[0]) for row in rows]
        return [tuple(getattr(row, f) for f in fields) for row in rows]


class Manager:
    def __init__(self, model):
        self.model = model

    def all(self):
        return QuerySet(self.model, {})

    def filter(self, **lookups):
        return QuerySet(self.model, lookups)

    def get(self, **lookups):
        return QuerySet(self.model, lookups).get()

    def count(self):
        return QuerySet(self.model, {}).count()

    def exists(self):
        return QuerySet(self.model, {}).exists()

    def values_list(self, *fields, flat=False):
        return QuerySet(self.model, {}).values_list(*fields, flat=flat)

    def create(self, **kwargs):
        obj = self.model(**kwargs)
        obj.save()
        return obj


def _fk_property(attr, related_name):
    """Lazy foreign-key descriptor: `note.folder` queries folders by folder_id."""
    column = attr + '_id'

    def getter(self):
        fk_id = getattr(self, column)
        if fk_id is None:
            return None
        return _REGISTRY[related_name].objects.get(id=fk_id)

    def setter(self, value):
        setattr(self, column, None if value is None else _to_id(value))

    return property(getter, setter)


class Model:
    _table = ''
    _ordering = 'id'
    # Column names in SELECT order. FK columns are "<attr>_id".
    _columns = ('id',)
    # FK attr -> related model name (resolved through the module registry).
    _fks = {}
    # Field defaults, like Django's default= (applied before kwargs).
    _defaults = {}
    DoesNotExist = DoesNotExist
    objects = None

    def __init_subclass__(cls, **kwargs):
        super().__init_subclass__(**kwargs)
        for attr, related in cls._fks.items():
            setattr(cls, attr, _fk_property(attr, related))

    def __init__(self, **kwargs):
        self.id = uuid.uuid4()
        self._persisted = False
        for column in self._columns[1:]:
            setattr(self, column, self._defaults.get(column))
        for attr in self._fks:
            setattr(self, attr + '_id', None)
        for key, value in kwargs.items():
            setattr(self, key, value)

    @classmethod
    def _column_for(cls, key):
        if key == 'pk':
            return 'id'
        if key in cls._fks:
            return key + '_id'
        return key

    @classmethod
    def _from_row(cls, row):
        obj = cls.__new__(cls)
        obj._persisted = True
        for column, value in zip(cls._columns, row):
            setattr(obj, column, uuid.UUID(value) if column == 'id' else value)
        return obj

    @property
    def pk(self):
        return self.id

    def _column_values(self):
        return {c: getattr(self, c) for c in self._columns[1:]}

    def save(self):
        now = now_utc()
        if not self._persisted:
            if 'created_at' in self._columns and getattr(self, 'created_at', None) is None:
                self.created_at = now
            if 'updated_at' in self._columns:
                self.updated_at = now
            values = self._column_values()
            cols = ['id'] + list(values)
            params = [str(self.id)] + list(values.values())
            marks = ', '.join(['%s'] * len(cols))
            names = ', '.join(f'`{c}`' for c in cols)
            execute(f'INSERT INTO `{self._table}` ({names}) VALUES ({marks})', params)
            self._persisted = True
            return
        if 'updated_at' in self._columns:
            self.updated_at = now
        values = self._column_values()
        assignments = ', '.join(f'`{c}` = %s' for c in values)
        execute(
            f'UPDATE `{self._table}` SET {assignments} WHERE id = %s',
            list(values.values()) + [str(self.id)],
        )

    def delete(self):
        execute(f'DELETE FROM `{self._table}` WHERE id = %s', [str(self.id)])
        self._persisted = False

    def refresh_from_db(self):
        fresh = type(self).objects.get(id=self.id)
        for column in self._columns[1:]:
            setattr(self, column, getattr(fresh, column))

    def __eq__(self, other):
        return type(other) is type(self) and other.id == self.id

    def __hash__(self):
        return hash((type(self).__name__, self.id))

    def __repr__(self):
        label = getattr(self, 'name', None) or getattr(self, 'title', None) or self.id
        return f'<{type(self).__name__}: {label}>'


class User:
    """Only what the tests need: pk/id/username, and create_user()."""

    def __init__(self, id, username):
        self.id = id
        self.username = username

    @property
    def pk(self):
        return self.id

    def __eq__(self, other):
        return isinstance(other, User) and other.id == self.id

    def __hash__(self):
        return hash(('User', self.id))

    def __repr__(self):
        return f'<User: {self.username}>'


class _UserManager:
    @staticmethod
    def create_user(username, password=None):
        return User(create_user_via_php(username, password), username)

    @staticmethod
    def get(username=None, id=None):
        if id is not None:
            rows = execute('SELECT id, username FROM users WHERE id = %s', [id])
        else:
            rows = execute('SELECT id, username FROM users WHERE username = %s', [username])
        if len(rows) != 1:
            raise DoesNotExist(f'user {username or id}')
        return User(rows[0][0], rows[0][1])


User.objects = _UserManager()


class Folder(Model):
    _table = 'folders'
    _ordering = 'name, created_at'
    _columns = ('id', 'owner_id', 'parent_id', 'name', 'created_at')
    _fks = {'owner': 'User', 'parent': 'Folder'}


class Note(Model):
    _table = 'notes'
    _ordering = 'title, created_at'
    _columns = ('id', 'owner_id', 'folder_id', 'title', 'body', 'created_at', 'updated_at')
    _fks = {'owner': 'User', 'folder': 'Folder'}
    _defaults = {'title': 'Untitled', 'body': ''}


Folder.objects = Manager(Folder)
Note.objects = Manager(Note)

_REGISTRY = {'User': User, 'Folder': Folder, 'Note': Note}
