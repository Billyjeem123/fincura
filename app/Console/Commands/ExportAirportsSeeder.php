<?php

namespace App\Console\Commands;

use App\Models\Airport;
use Illuminate\Console\Command;

class ExportAirportsSeeder extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:export-airports-seeder';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Command description';

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        $airports = Airport::all()->toArray();

        $content = "<?php\n\nnamespace Database\Seeders;\n\n";
        $content .= "use App\Models\Airport;\n";
        $content .= "use Illuminate\Database\Seeder;\n\n";
        $content .= "class AirportSeeder extends Seeder\n{\n";
        $content .= "    public function run(): void\n    {\n";
        $content .= "        \$airports = " . var_export($airports, true) . ";\n\n";
        $content .= "        foreach (\$airports as \$airport) {\n";
        $content .= "            Airport::updateOrCreate(\n";
        $content .= "                ['airport_code' => \$airport['airport_code']],\n";
        $content .= "                \$airport\n";
        $content .= "            );\n";
        $content .= "        }\n";
        $content .= "    }\n}\n";

        file_put_contents(
            database_path('seeders/AirportSeeder.php'),
            $content
        );

        $this->info('AirportSeeder created successfully!');
    }
}
