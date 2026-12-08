#!/bin/bash

#regenerate .pot file
sh ./genpot.sh

#The payment popup loads the unminified css and js files (the minified copies were removed after 2.1.7).

stable=$(grep "Stable tag:" ./stripe-payments/readme.txt)
version=$(echo $stable | sed 's/Stable tag://' | xargs)
rm -f ./stripe-payments_$version.zip
zip -r -q -J -X ./stripe-payments_$version.zip ./stripe-payments/ -x *_debug_log.txt
