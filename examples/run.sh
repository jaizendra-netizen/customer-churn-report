#!/bin/sh
# examples/customers.csv is made-up data: 400 customers at the start of Q1 2026, 20 cancel, mostly small accounts.
set -e
php bin/churn-report --file examples/customers.csv --from 2026-01-01 --to 2026-03-31 --by segment,reason,cohort
