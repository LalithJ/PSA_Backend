<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PeopleSeeder extends Seeder
{
    public function run(): void
    {
        // Clear existing data
        DB::table('social_profiles')->delete();
        DB::table('education')->delete();
        DB::table('experience')->delete();
        DB::table('people')->delete();

        // People Data
        $people = [
            [
                'id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11',
                'first_name' => 'Sarah',
                'last_name' => 'Johnson',
                'email' => 'sarah.johnson@email.com',
                'phone' => '+1 (555) 123-4567',
                'company' => 'Google',
                'position' => 'Senior Software Engineer',
                'location' => 'Mountain View, CA',
                'linkedin_url' => 'https://linkedin.com/in/sarahjohnson',
                'avatar_url' => 'https://images.unsplash.com/photo-1494790108755-2616b612b786?w=150&h=150&fit=crop&crop=face',
                'bio' => 'Passionate software engineer with 8+ years of experience in full-stack development. I love building scalable applications and mentoring junior developers.',
                'skills' => json_encode(['React', 'TypeScript', 'Node.js', 'Python', 'AWS', 'Docker', 'Kubernetes']),
                'last_updated' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a12',
                'first_name' => 'Michael',
                'last_name' => 'Chen',
                'email' => 'michael.chen@email.com',
                'phone' => '+1 (555) 234-5678',
                'company' => 'Microsoft',
                'position' => 'Product Manager',
                'location' => 'Seattle, WA',
                'linkedin_url' => 'https://linkedin.com/in/michaelchen',
                'avatar_url' => 'https://images.unsplash.com/photo-1507003211169-0a1dd7228f2d?w=150&h=150&fit=crop&crop=face',
                'bio' => 'Strategic product manager with expertise in B2B SaaS platforms. I focus on user-centered design and data-driven decision making.',
                'skills' => json_encode(['Product Strategy', 'Agile', 'Analytics', 'User Research', 'SQL', 'Figma']),
                'last_updated' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a13',
                'first_name' => 'Emily',
                'last_name' => 'Rodriguez',
                'email' => 'emily.rodriguez@email.com',
                'phone' => '+1 (555) 345-6789',
                'company' => 'Apple',
                'position' => 'UX Designer',
                'location' => 'Cupertino, CA',
                'linkedin_url' => 'https://linkedin.com/in/emilyrodriguez',
                'avatar_url' => 'https://images.unsplash.com/photo-1438761681033-6461ffad8d80?w=150&h=150&fit=crop&crop=face',
                'bio' => 'Creative UX designer focused on creating intuitive user experiences. I believe in the power of design to solve complex problems.',
                'skills' => json_encode(['Figma', 'User Research', 'Prototyping', 'Design Systems', 'Sketch', 'Adobe Creative Suite']),
                'last_updated' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a14',
                'first_name' => 'David',
                'last_name' => 'Kim',
                'email' => 'david.kim@email.com',
                'phone' => '+1 (555) 456-7890',
                'company' => 'Netflix',
                'position' => 'Data Scientist',
                'location' => 'Los Gatos, CA',
                'linkedin_url' => 'https://linkedin.com/in/davidkim',
                'avatar_url' => 'https://images.unsplash.com/photo-1472099645785-5658abf4ff4e?w=150&h=150&fit=crop&crop=face',
                'bio' => 'Data scientist passionate about machine learning and big data. I enjoy solving complex problems using statistical analysis and AI.',
                'skills' => json_encode(['Python', 'Machine Learning', 'TensorFlow', 'SQL', 'R', 'Apache Spark', 'Tableau']),
                'last_updated' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a15',
                'first_name' => 'Lisa',
                'last_name' => 'Wang',
                'email' => 'lisa.wang@email.com',
                'phone' => '+1 (555) 567-8901',
                'company' => 'Tesla',
                'position' => 'DevOps Engineer',
                'location' => 'Palo Alto, CA',
                'linkedin_url' => 'https://linkedin.com/in/lisawang',
                'avatar_url' => 'https://images.unsplash.com/photo-1544005313-94ddf0286df2?w=150&h=150&fit=crop&crop=face',
                'bio' => 'DevOps engineer with expertise in cloud infrastructure and automation. I enjoy building scalable and reliable systems.',
                'skills' => json_encode(['AWS', 'Docker', 'Kubernetes', 'Terraform', 'Jenkins', 'Python', 'Bash']),
                'last_updated' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ];

        DB::table('people')->insert($people);

        // Experience Data
        $experiences = [
            // Sarah Johnson's Experience
            ['id' => 'b0eebc99-9c0b-4ef8-bb6d-6bb9bd380a21', 'person_id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11', 'company' => 'Google', 'position' => 'Senior Software Engineer', 'start_date' => '2020-01-01', 'end_date' => null, 'description' => 'Leading development of scalable web applications using React and Node.js', 'current' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'b0eebc99-9c0b-4ef8-bb6d-6bb9bd380a22', 'person_id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11', 'company' => 'Microsoft', 'position' => 'Software Engineer', 'start_date' => '2018-06-01', 'end_date' => '2019-12-31', 'description' => 'Developed enterprise applications using C# and .NET Core', 'current' => false, 'created_at' => now(), 'updated_at' => now()],

            // Michael Chen's Experience
            ['id' => 'b0eebc99-9c0b-4ef8-bb6d-6bb9bd380a23', 'person_id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a12', 'company' => 'Microsoft', 'position' => 'Product Manager', 'start_date' => '2019-03-01', 'end_date' => null, 'description' => 'Managing product roadmap and feature development for enterprise software', 'current' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'b0eebc99-9c0b-4ef8-bb6d-6bb9bd380a24', 'person_id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a12', 'company' => 'Amazon', 'position' => 'Associate Product Manager', 'start_date' => '2017-08-01', 'end_date' => '2019-02-28', 'description' => 'Worked on e-commerce platform features and customer experience improvements', 'current' => false, 'created_at' => now(), 'updated_at' => now()],

            // Emily Rodriguez's Experience
            ['id' => 'b0eebc99-9c0b-4ef8-bb6d-6bb9bd380a25', 'person_id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a13', 'company' => 'Apple', 'position' => 'UX Designer', 'start_date' => '2021-06-01', 'end_date' => null, 'description' => 'Designing user interfaces for iOS applications and web platforms', 'current' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'b0eebc99-9c0b-4ef8-bb6d-6bb9bd380a26', 'person_id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a13', 'company' => 'Facebook', 'position' => 'UI/UX Designer', 'start_date' => '2019-09-01', 'end_date' => '2021-05-31', 'description' => 'Designed social media features and mobile applications', 'current' => false, 'created_at' => now(), 'updated_at' => now()],

            // David Kim's Experience
            ['id' => 'b0eebc99-9c0b-4ef8-bb6d-6bb9bd380a27', 'person_id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a14', 'company' => 'Netflix', 'position' => 'Data Scientist', 'start_date' => '2020-08-01', 'end_date' => null, 'description' => 'Building recommendation algorithms and analyzing user behavior patterns', 'current' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'b0eebc99-9c0b-4ef8-bb6d-6bb9bd380a28', 'person_id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a14', 'company' => 'Uber', 'position' => 'Data Analyst', 'start_date' => '2018-07-01', 'end_date' => '2020-07-31', 'description' => 'Analyzed ride-sharing data to optimize pricing and routing algorithms', 'current' => false, 'created_at' => now(), 'updated_at' => now()],

            // Lisa Wang's Experience
            ['id' => 'b0eebc99-9c0b-4ef8-bb6d-6bb9bd380a29', 'person_id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a15', 'company' => 'Tesla', 'position' => 'DevOps Engineer', 'start_date' => '2021-01-01', 'end_date' => null, 'description' => 'Managing cloud infrastructure and CI/CD pipelines for autonomous vehicle software', 'current' => true, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'b0eebc99-9c0b-4ef8-bb6d-6bb9bd380a2a', 'person_id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a15', 'company' => 'Airbnb', 'position' => 'Site Reliability Engineer', 'start_date' => '2019-06-01', 'end_date' => '2020-12-31', 'description' => 'Ensured high availability and performance of web applications', 'current' => false, 'created_at' => now(), 'updated_at' => now()],
        ];

        DB::table('experience')->insert($experiences);

        // Education Data
        $education = [
            // Sarah Johnson's Education
            ['id' => 'c0eebc99-9c0b-4ef8-bb6d-6bb9bd380a31', 'person_id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11', 'institution' => 'Stanford University', 'degree' => 'Master of Science', 'field' => 'Computer Science', 'start_date' => '2016-09-01', 'end_date' => '2018-06-01', 'gpa' => 3.8, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'c0eebc99-9c0b-4ef8-bb6d-6bb9bd380a32', 'person_id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11', 'institution' => 'UC Berkeley', 'degree' => 'Bachelor of Science', 'field' => 'Computer Science', 'start_date' => '2012-09-01', 'end_date' => '2016-06-01', 'gpa' => 3.6, 'created_at' => now(), 'updated_at' => now()],

            // Michael Chen's Education
            ['id' => 'c0eebc99-9c0b-4ef8-bb6d-6bb9bd380a33', 'person_id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a12', 'institution' => 'UC Berkeley', 'degree' => 'Bachelor of Science', 'field' => 'Business Administration', 'start_date' => '2014-09-01', 'end_date' => '2018-06-01', 'gpa' => 3.6, 'created_at' => now(), 'updated_at' => now()],

            // Emily Rodriguez's Education
            ['id' => 'c0eebc99-9c0b-4ef8-bb6d-6bb9bd380a34', 'person_id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a13', 'institution' => 'Art Center College of Design', 'degree' => 'Bachelor of Fine Arts', 'field' => 'Graphic Design', 'start_date' => '2017-09-01', 'end_date' => '2021-06-01', 'gpa' => 3.9, 'created_at' => now(), 'updated_at' => now()],

            // David Kim's Education
            ['id' => 'c0eebc99-9c0b-4ef8-bb6d-6bb9bd380a35', 'person_id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a14', 'institution' => 'MIT', 'degree' => 'Master of Science', 'field' => 'Data Science', 'start_date' => '2016-09-01', 'end_date' => '2018-06-01', 'gpa' => 3.9, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'c0eebc99-9c0b-4ef8-bb6d-6bb9bd380a36', 'person_id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a14', 'institution' => 'UC San Diego', 'degree' => 'Bachelor of Science', 'field' => 'Mathematics', 'start_date' => '2012-09-01', 'end_date' => '2016-06-01', 'gpa' => 3.7, 'created_at' => now(), 'updated_at' => now()],

            // Lisa Wang's Education
            ['id' => 'c0eebc99-9c0b-4ef8-bb6d-6bb9bd380a37', 'person_id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a15', 'institution' => 'Carnegie Mellon University', 'degree' => 'Master of Science', 'field' => 'Computer Science', 'start_date' => '2017-09-01', 'end_date' => '2019-06-01', 'gpa' => 3.8, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'c0eebc99-9c0b-4ef8-bb6d-6bb9bd380a38', 'person_id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a15', 'institution' => 'University of Washington', 'degree' => 'Bachelor of Science', 'field' => 'Computer Science', 'start_date' => '2013-09-01', 'end_date' => '2017-06-01', 'gpa' => 3.5, 'created_at' => now(), 'updated_at' => now()],
        ];

        DB::table('education')->insert($education);

        // Social Profiles Data
        $socialProfiles = [
            // Sarah Johnson's Social Profiles
            ['id' => 'd0eebc99-9c0b-4ef8-bb6d-6bb9bd380a41', 'person_id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11', 'platform' => 'LinkedIn', 'url' => 'https://linkedin.com/in/sarahjohnson', 'username' => 'sarahjohnson', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'd0eebc99-9c0b-4ef8-bb6d-6bb9bd380a42', 'person_id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a11', 'platform' => 'GitHub', 'url' => 'https://github.com/sarahjohnson', 'username' => 'sarahjohnson', 'created_at' => now(), 'updated_at' => now()],

            // Michael Chen's Social Profiles
            ['id' => 'd0eebc99-9c0b-4ef8-bb6d-6bb9bd380a43', 'person_id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a12', 'platform' => 'LinkedIn', 'url' => 'https://linkedin.com/in/michaelchen', 'username' => 'michaelchen', 'created_at' => now(), 'updated_at' => now()],

            // Emily Rodriguez's Social Profiles
            ['id' => 'd0eebc99-9c0b-4ef8-bb6d-6bb9bd380a44', 'person_id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a13', 'platform' => 'LinkedIn', 'url' => 'https://linkedin.com/in/emilyrodriguez', 'username' => 'emilyrodriguez', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'd0eebc99-9c0b-4ef8-bb6d-6bb9bd380a45', 'person_id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a13', 'platform' => 'Dribbble', 'url' => 'https://dribbble.com/emilyrodriguez', 'username' => 'emilyrodriguez', 'created_at' => now(), 'updated_at' => now()],

            // David Kim's Social Profiles
            ['id' => 'd0eebc99-9c0b-4ef8-bb6d-6bb9bd380a46', 'person_id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a14', 'platform' => 'LinkedIn', 'url' => 'https://linkedin.com/in/davidkim', 'username' => 'davidkim', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 'd0eebc99-9c0b-4ef8-bb6d-6bb9bd380a47', 'person_id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a14', 'platform' => 'GitHub', 'url' => 'https://github.com/davidkim', 'username' => 'davidkim', 'created_at' => now(), 'updated_at' => now()],

            // Lisa Wang's Social Profiles
            ['id' => 'd0eebc99-9c0b-4ef8-bb6d-6bb9bd380a48', 'person_id' => 'a0eebc99-9c0b-4ef8-bb6d-6bb9bd380a15', 'platform' => 'LinkedIn', 'url' => 'https://linkedin.com/in/lisawang', 'username' => 'lisawang', 'created_at' => now(), 'updated_at' => now()],
        ];

        DB::table('social_profiles')->insert($socialProfiles);

        $this->command->info('Sample people data seeded successfully!');
        $this->command->info('Total people: ' . count($people));
        $this->command->info('Total experiences: ' . count($experiences));
        $this->command->info('Total education records: ' . count($education));
        $this->command->info('Total social profiles: ' . count($socialProfiles));
    }
}
