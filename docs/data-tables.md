# Data Tables (paged lists)

A list endpoint that a front-end table can page, sort, search and filter
server-side takes three pieces: a definition of what's allowed, a route, and one
repository method. `GET /users` is the reference
([`UsersTable`](../src/Modules/Users/UsersTable.php)).

## 1. Define the table

One class per list, next to the module's repository:

```php
final class TicketsTable extends DataTable
{
    public function from(): string
    {
        return 'tickets t LEFT JOIN org_units o ON o.id = t.org_unit_id';
    }

    public function select(): string   // default '*'
    {
        return 't.*, o.name AS org_unit_name';
    }

    public function key(): string      // default 'id': unique, sorted on last
    {
        return 't.id';
    }

    public function columns(): array
    {
        return [
            Column::int('id', 't.id')->sortable()->filterable(),
            Column::string('title', 't.title')->sortable()->searchable()->filterable(),
            Column::enum('status', TicketStatus::class, 't.status')->sortable()->filterable(),
            Column::bool('urgent', 't.urgent')->filterable(),
            Column::date('due', 't.due')->sortable()->filterable(),
            Column::dateTime('created_at', 't.created_at')->sortable()->filterable(),
            Column::string('org_unit_name', 'o.name')->sortable()->searchable(),
        ];
    }

    public function defaultSort(): string { return '-created_at'; }
    public function perPage(): int { return 25; }       // default 25
    public function maxPerPage(): int { return 100; }   // default 100
}
```

- The column **name** is what the front-end uses in `sort` and `filter[...]`.
  It should be the JSON field name. The second argument is the SQL expression,
  and it defaults to the name.
- Nothing is sortable, searchable or filterable unless you switch it on. Only
  string and enum columns can be searchable.
- Types: `string`, `int`, `float`, `bool`, `date`, `dateTime`, `enum(name, Enum::class)`.
  The type decides how filter values are parsed and which operators are allowed.
- Grouped or aggregated data: `from()` returns `(SELECT … GROUP BY …) AS t`, so
  that its result columns can be filtered too.

The request only picks from this whitelist, and every value is bound as a
parameter. SQL never comes from the request.

## 2. The route

```php
/**
 * List tickets, a page at a time.
 *
 * @return Page<Ticket>
 */
#[Paginated(TicketsTable::class)]
#[Route('GET', '/')]
public function index(TableQuery $query, Identity $me): Page
{
    return $this->tickets->page($query, $me->id);
}
```

`#[Paginated]` validates the query string into the `TableQuery` argument and
answers 422 on bad input. It also puts the parameters into the OpenAPI document.
`@return Page<Ticket>` gives the response its type (`TicketPage`).

## 3. The repository

```php
/** @return Page<Ticket> */
public function page(TableQuery $query, string $assignee): Page
{
    return $this->paginate($query, Ticket::class, 't.assignee = ?', [$assignee]);
}
```

The optional condition is ANDed to whatever the request asked for. Put row-level
access ("only my tickets") there and not in the front-end's filters, because the
front-end can drop its own filters. `$page->map(fn ($ticket) => …)` converts the
items when the response shape differs from the entity.

## The request

```
GET /tickets?page=2&per_page=50
            &sort=-urgent,due                      comma-separated, "-" = descending
            &search=printer finance                every word must be in some searchable column
            &filter[status]=open                   equals
            &filter[status][in]=open,waiting       one of (or filter[status][in][]=open&…)
            &filter[due][gte]=2026-12-01&filter[due][lt]=2027-01-01
            &filter[org_unit_id][null]=true
```

| Operator | Types |
|---|---|
| `eq` (default), `ne`, `in`, `null` (`true`/`false`) | all (bool: `eq`, `null` only) |
| `lt`, `lte`, `gt`, `gte` | int, float, date, dateTime |
| `contains`, `starts` | string |

- Dates are `YYYY-MM-DD`.
- Date-times are ISO 8601. A plain date means midnight.
- A date-time is compared in the application's time zone, the same zone the API
  prints dates in, so a value copied from a response matches.
- `%`, `_` and `[` are matched literally in `search`, `contains` and `starts`.
- Case sensitivity follows the database collation. MSSQL's default is
  case-insensitive. sqlite's LIKE is case-insensitive for ASCII only, and its
  sorting is binary.

Any of the following answers 422, with one message per parameter (`page`,
`per_page`, `sort`, `search`, `filter.<column>`):

- an unknown or non-sortable column
- an unknown operator
- a malformed value
- `per_page` above the maximum

The front-end bug shows up at once instead of as a silently unfiltered list.
Unrelated query parameters are ignored, and a page past the end returns empty
`items`.

## The response

```json
{
  "items": [{ "id": 7, "title": "…" }],
  "page": 2,
  "per_page": 50,
  "total": 312,
  "total_pages": 7
}
```

Each request runs two queries: a `COUNT(*)` and the page itself (MSSQL:
`OFFSET … FETCH`, sqlite: `LIMIT`). Index the columns you sort and filter on
for big tables. Ties are always broken by `key()`, so rows never repeat or go
missing between pages.

## Without HTTP

`TableQuery::fromArray([...], new TicketsTable())` builds the same query from
an array, for example for an export or a test. `new Paginator($connection)`
returns rows as arrays instead of entities.
