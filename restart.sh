php artisan migrate
php artisan queue:restart
php artisan db:seed --class=JobScheduler
chmod -R 777 * > /dev/null
