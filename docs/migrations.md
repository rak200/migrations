# Migrations

## `Migration`

A migration is a class that implements `Migration`. Its `up()` returns the steps of one change to the database, as builders of [rak200/sql-builder](https://github.com/rak200/sql-builder):

```php
use Rak200\Migrations\Migration;
use Rak200\SqlBuilder\Ddl\Column;
use Rak200\SqlBuilder\Ddl\Enum\DataType;
use Rak200\SqlBuilder\Ddl\Table;
use Rak200\SqlBuilder\Dialect\Dialect;

return new class implements Migration {
    public function up(Dialect $dialect): iterable
    {
        yield Table::alter('users')->addColumn(Column::create('plan_id', DataType::Int));
    }
};
```

- `up()` runs nothing and receives no connection. The steps are rendered for the engine in `$dialect`.
- It has to give the same steps every time it is called, so it uses no date of today and no random value.

## `Version`

A migration's version is the UTC time it was created, as 14 digits. `Version` holds one, and refuses anything else with an `InvalidArgumentException`, a day that does not exist included:

```php
use Rak200\Migrations\Version;

$version = new Version('20261216143000');

$version->value;   // '20261216143000'
(string) $version; // '20261216143000'
```

| Member | What it is |
| --- | --- |
| `__construct(string $value)` | reads the 14 digits, or refuses them |
| `$value` | the 14 digits |
| `__toString()` | the same, for a version used as text |

As text, versions sort in the order of their times.
