<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class BriefTemplateSeeder extends Seeder
{
    public function run(): void
    {
        $templates = [
            [
                'slug'        => 'full',
                'name'        => 'Full Brief',
                'description' => 'All sections included — the default output.',
                'sections'    => [
                    'meta'        => true,
                    'description' => true,
                    'comments'    => ['enabled' => true, 'max' => 10],
                    'linked'      => true,
                    'code_refs'   => true,
                    'confluence'  => true,
                    'attachments' => true,
                ],
            ],
            [
                'slug'        => 'quick',
                'name'        => 'Quick Scan',
                'description' => 'Title, status, and last 2 comments. Fast daily triage.',
                'sections'    => [
                    'meta'        => true,
                    'description' => false,
                    'comments'    => ['enabled' => true, 'max' => 2],
                    'linked'      => false,
                    'code_refs'   => false,
                    'confluence'  => false,
                    'attachments' => false,
                ],
            ],
            [
                'slug'        => 'code-review',
                'name'        => 'Code Review',
                'description' => 'Title, meta, description, code refs, and linked tickets. Optimised for PR review.',
                'sections'    => [
                    'meta'        => true,
                    'description' => true,
                    'comments'    => ['enabled' => false, 'max' => 0],
                    'linked'      => true,
                    'code_refs'   => true,
                    'confluence'  => false,
                    'attachments' => false,
                ],
            ],
        ];

        foreach ($templates as $data) {
            $this->insertIfMissing($data);
        }
    }

    /**
     * Insert-only, so Owner edits survive. Not insertOrIgnore: system rows have a
     * NULL group_id, which a unique key never matches.
     */
    private function insertIfMissing(array $data): void
    {
        $key = ['slug' => $data['slug'], 'group_id' => null, 'is_system' => true];

        if (DB::table('brief_templates')->where($key)->exists()) {
            return;
        }

        DB::table('brief_templates')->insert($key + [
            'name'        => $data['name'],
            'description' => $data['description'],
            'sections'    => json_encode($data['sections']),
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);
    }
}
