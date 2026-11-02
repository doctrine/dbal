Derived schema objects
======================

Besides the objects of the application's schema, the database may report
objects that exist because of them:

- the index that the database may create to *back* a primary key or unique
  constraint, which means to implement the constraint;
- a unique constraint that the database reports for a unique index.

The DBAL calls such an object *derived*, and an object of the application's
schema *declared*. ``Index::getOrigin()`` and ``UniqueConstraint::getOrigin()``
tell them apart.

How the DBAL treats derived objects
-----------------------------------

The DBAL emits DDL only for declared objects. The database maintains the
derived ones itself.

Only introspection produces derived objects. An index or unique constraint that
the application creates or changes is declared.

A table created from ``Table::edit()`` may not contain the derived objects that
the edits affect. Only a table that was just introspected reports all of its
derived objects.

How constraints and indexes are attached
---------------------------------------

``introspectTables()``, ``introspectTableByUnquotedName()`` and
``introspectTableByQuotedName()`` attach the constraints and indexes of the
tables that they return to each other:

- ``PrimaryKeyConstraint::getBackingIndex()`` and
  ``UniqueConstraint::getBackingIndex()`` return the index that backs the
  constraint.
- On MySQL and MariaDB, ``Index::getDerivedUniqueConstraint()`` returns the
  unique constraint that the database reports for the index.

While such an index backs a primary key, the database refuses to drop the
index, so the comparator doesn't drop it.

Foreign key indexes
-------------------

On MySQL and MariaDB, each foreign key has an index that *supports* it: an
index whose first columns are the foreign key's columns. If the application
doesn't declare such an index, the database creates one. The database doesn't
report that it created the index, so introspection reports the index as
declared.

When the DBAL alters such a table, each foreign key still has an index that
supports it afterwards, whether or not the application's schema declares one.
