<?php
// =====================================================
// Box Music Academy — site content
// One place for courses, teachers, videos, achievements and FAQs.
// Pages read from here; edit text here rather than in the templates.
// =====================================================

const BMA_ASSET_V = '12'; // bump when images are replaced in place, so browsers fetch the new file
const BMA_PRICE_30 = 17;
const BMA_PRICE_60 = 34;

$BMA_CENTRES = [
  ['name' => 'Chadwell Heath', 'street' => '60 High Road', 'town' => 'Chadwell Heath, Romford', 'postcode' => 'RM6 6PP'],
  ['name' => 'Chelmsford',     'street' => '4B Corporation Road', 'town' => 'Chelmsford', 'postcode' => 'CM1 2AR'],
];
function bma_map_url(array $c): string { return 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($c['street'] . ', ' . $c['town'] . ' ' . $c['postcode']); }

$BMA_COURSES = [
  'piano' => [
    'name'     => 'Piano',
    'title'    => 'Piano Lessons',
    'category' => 'Keyboard instruments',
    'icon'     => 'piano',
    'photo'    => 'courses/piano.webp',
    'tagline'  => 'Build confidence, technique and musical expression.',
    'intro'    => 'From your very first notes to graded exams and recitals, our piano lessons build solid technique, confident reading and real musical expression. We teach classical, pop, film and jazz styles, so every student plays music they love.',
    'age'      => 'Ages 4 to adult',
    'level'    => 'Beginner to Grade 8',
    'format'   => 'One-to-one lessons',
    'duration' => '30 or 60 minutes',
    'exams'    => ['ABRSM', 'ABRSM Jazz', 'Trinity', 'RSL', 'MTB'],
    'learn'    => [
      'Posture, hand position and finger technique from day one',
      'Reading music fluently, plus playing by ear',
      'Scales, arpeggios and technical exercises for exams',
      'Classical, pop, film and jazz repertoire',
      'Regular performance opportunities at our showcases',
    ],
    'video'    => 'keyboard-recital-2',
  ],
  'guitar' => [
    'name'     => 'Guitar',
    'title'    => 'Guitar Lessons',
    'category' => 'String instruments',
    'icon'     => 'guitar',
    'photo'    => 'courses/guitar.webp',
    'tagline'  => 'From your first chord to your first performance.',
    'intro'    => 'Acoustic, electric or classical: our guitar lessons take you from your first chord to confident performance. Learn the songs you love while building proper technique, rhythm and the theory behind it.',
    'age'      => 'Ages 6 to adult',
    'level'    => 'Beginner to advanced',
    'format'   => 'One-to-one lessons',
    'duration' => '30 or 60 minutes',
    'exams'    => ['RSL (Rockschool)', 'LCM', 'Trinity'],
    'learn'    => [
      'Chords, strumming patterns and rhythm',
      'Fingerstyle, riffs and lead playing',
      'Reading tab and standard notation',
      'Acoustic, electric and classical styles',
      'Rockschool and LCM exam preparation',
    ],
    'video'    => 'electric-guitar-recital',
  ],
  'violin' => [
    'name'     => 'Violin',
    'title'    => 'Violin Lessons',
    'category' => 'Bowed strings',
    'icon'     => 'music-2',
    'photo'    => 'courses/violin.webp',
    'tagline'  => 'Beautiful tone, built on great foundations.',
    'intro'    => 'Violin rewards patience like no other instrument. We focus on a relaxed bow hold, good posture and a beautiful tone from the very first lesson, then build steadily towards graded exams and performance.',
    'age'      => 'Ages 5 to adult',
    'level'    => 'Beginner to Grade 8',
    'format'   => 'One-to-one lessons',
    'duration' => '30 or 60 minutes',
    'exams'    => ['ABRSM', 'Trinity'],
    'learn'    => [
      'Correct bow hold, posture and tone production',
      'Scales, studies and pieces at every level',
      'Reading music and sight-reading',
      'Ear training and intonation',
      'ABRSM and Trinity exam preparation',
    ],
    'video'    => null,
  ],
  'singing' => [
    'name'     => 'Singing',
    'title'    => 'Singing Lessons',
    'category' => 'Voice',
    'icon'     => 'mic-vocal',
    'photo'    => 'courses/singing.webp',
    'tagline'  => 'Find your voice and sing with confidence.',
    'intro'    => 'Discover what your voice can do. Our singing lessons cover breathing, healthy technique, range and performance confidence across pop, musical theatre and classical styles.',
    'age'      => 'Ages 7 to adult',
    'level'    => 'Beginner to advanced',
    'format'   => 'One-to-one lessons',
    'duration' => '30 or 60 minutes',
    'exams'    => ['LCM', 'Trinity', 'RSL'],
    'learn'    => [
      'Breath control and healthy vocal technique',
      'Pitch, range and tone development',
      'Pop, musical theatre and classical styles',
      'Microphone technique and stage confidence',
      'Audition and exam preparation',
    ],
    'video'    => 'vocal-guitar-duet',
  ],
  'theory' => [
    'name'     => 'Music Theory',
    'title'    => 'Music Theory Lessons',
    'category' => 'Musicianship',
    'icon'     => 'book-open',
    'photo'    => 'courses/theory.webp',
    'tagline'  => 'Understand the music you play.',
    'intro'    => 'Theory is the language of music. Understanding it makes every musician faster at learning, more confident at reading and more creative. We prepare students for graded theory exams and support GCSE and A-Level music.',
    'age'      => 'Ages 7 to adult',
    'level'    => 'Grade 1 to Grade 8',
    'format'   => 'One-to-one lessons',
    'duration' => '30 or 60 minutes',
    'exams'    => ['ABRSM Theory', 'Trinity Theory'],
    'learn'    => [
      'Notation, rhythm, keys and scales',
      'Intervals, chords and harmony',
      'Ear training and aural skills',
      'Composition basics',
      'GCSE and A-Level music support',
    ],
    'video'    => null,
  ],
];

// Teacher bios are from the current boxmusicacademy.com site.
// photo: null shows a branded avatar. Add a real photo as images/teachers/<slug>.webp.
$BMA_TEACHERS = [
  [
    'slug'  => 'jelena',
    'name'  => 'Miss Jelena',
    'role'  => 'Piano & Music Theory',
    'icon'  => 'piano',
    'creds' => ['Degree in Piano', '7 years teaching', 'ABRSM · Trinity · RSL'],
    'bio'   => 'A classical pianist with a degree in piano and 7 years of experience teaching piano, music theory and harmony. Jelena works with students of every level, from 4-year-olds to adults, and specialises in preparing students for ABRSM, ABRSM Jazz, Rockschool and Trinity exams. She is just as happy helping students who simply want to play and progress without exams.',
  ],
  [
    'slug'  => 'joe',
    'name'  => 'Mr Joe',
    'role'  => 'Piano & Singing',
    'icon'  => 'mic-vocal',
    'creds' => ['Degree in Piano', '10 years teaching', 'LCM Popular Singing'],
    'bio'   => 'A classical pianist with a degree in piano and 10 years of experience teaching piano, music theory and harmony to students from age 4 to adult. Joe holds ABRSM piano Grades 5, 6 and 7 and Grade 5 theory, as well as LCM popular singing grades, and prepares students for ABRSM, ABRSM Jazz, Rockschool and Trinity exams.',
  ],
  [
    'slug'  => 'sophie',
    'name'  => 'Miss Sophie',
    'role'  => 'Piano & Singing',
    'icon'  => 'music',
    'creds' => ['ABRSM Grade 7 Piano', 'Grade 5 Theory', 'Experienced performer'],
    'bio'   => 'Classically trained on the piano, Sophie has taught privately for several years and has plenty of experience performing in front of an audience. She believes in a fun approach to learning and to graded exams, and helps children and adults alike reach their full potential.',
  ],
];

// Real performances from our December 2026 student showcase.
$BMA_VIDEOS = [
  ['id' => 'promo',                    'title' => 'What\'s inside the box? (30s promo)', 'tag' => 'other', 'len' => '0:30'],
  ['id' => 'keyboard-recital-2',       'title' => 'Keyboard performance',     'tag' => 'piano',   'len' => '0:23'],
  ['id' => 'vocal-guitar-duet',        'title' => 'Vocal & guitar duet',      'tag' => 'singing', 'len' => '0:39'],
  ['id' => 'electric-guitar-recital',  'title' => 'Electric guitar solo',     'tag' => 'guitar',  'len' => '0:22'],
  ['id' => 'brass-recital',            'title' => 'Brass performance',        'tag' => 'other',   'len' => '0:30'],
  ['id' => 'singing-recital',          'title' => 'Solo singing',             'tag' => 'singing', 'len' => '0:27'],
  ['id' => 'keyboard-recital-5',       'title' => 'Piano recital',            'tag' => 'piano',   'len' => '0:16'],
  ['id' => 'keyboard-recital-1',       'title' => 'Keyboard showcase',        'tag' => 'piano',   'len' => '0:16'],
  ['id' => 'keyboard-recital-3',       'title' => 'First performance',        'tag' => 'piano',   'len' => '0:15'],
  ['id' => 'keyboard-recital-4',       'title' => 'Keyboard piece',           'tag' => 'piano',   'len' => '0:26'],
  ['id' => 'keyboard-recital-6',       'title' => 'Young pianist',            'tag' => 'piano',   'len' => '0:14'],
  ['id' => 'winter-concert-finale',    'title' => 'Woodwind performance',          'tag' => 'other',   'len' => '0:27'],
  ['id' => 'piano-practice-session',   'title' => 'Inside a piano lesson',    'tag' => 'piano',   'len' => '1:29'],
];

// Student results. Names are shortened to first name + initial on the website.
$BMA_ACHIEVEMENTS = [
  ['img' => 'mtb-piano-grade4-merit.webp',     'student' => 'David C.',  'title' => 'Grade 4 Piano',            'result' => 'Merit',       'board' => 'MTB',   'year' => '2025'],
  ['img' => 'mtb-piano-grade2-marksheet.webp', 'student' => 'Caspar',    'title' => 'Grade 2 Piano · 78/100',   'result' => 'Merit',       'board' => 'MTB',   'year' => '2026'],
  ['img' => 'lcm-guitar-distinction.webp',     'student' => 'Kyaan S.',  'title' => 'Acoustic Guitar Step 2',   'result' => 'Distinction', 'board' => 'LCM',   'year' => '2022'],
  ['img' => 'abrsm-piano-merit.webp',          'student' => 'Simar P.',  'title' => 'Piano exam',               'result' => 'Merit',       'board' => 'ABRSM', 'year' => ''],
  ['img' => 'lcm-guitar-report.webp',          'student' => 'Kyaan S.',  'title' => 'Guitar exam report · 86.5', 'result' => 'Distinction', 'board' => 'LCM',   'year' => '2022'],
  ['img' => 'mtb-piano-marksheet-framed.webp', 'student' => 'David C.',  'title' => 'Grade 4 Piano mark sheet', 'result' => 'Merit',       'board' => 'MTB',   'year' => '2025'],
  ['img' => 'abrsm-piano-report-1.webp',       'student' => '',          'title' => 'Piano exam report',        'result' => 'Pass',        'board' => 'ABRSM', 'year' => ''],
];

$BMA_AWARDS = [
  ['img' => 'award-comfort.webp', 'student' => 'Comfort O.', 'grade' => 'ABRSM Grade 5', 'note' => 'Distinction'],
  ['img' => 'award-neda.webp',    'student' => 'Neda A.',    'grade' => 'ABRSM Grade 3', 'note' => ''],
  ['img' => 'award-simar.webp',   'student' => 'Simar P.',   'grade' => 'ABRSM Grade 3', 'note' => ''],
  ['img' => 'award-patrick.webp', 'student' => 'Patrick D.', 'grade' => 'ABRSM Grade 2', 'note' => ''],
  ['img' => 'award-riya.webp',    'student' => 'Riya S.',    'grade' => 'ABRSM Grade 2', 'note' => ''],
  ['img' => 'award-sai.webp',     'student' => 'Sai S.',     'grade' => 'ABRSM Grade 1', 'note' => ''],
];

// Genuine examiner feedback, from a 2026 MTB Grade 2 Piano mark sheet.
// Add real parent/student reviews here as you collect them (with permission).
$BMA_QUOTES = [
  ['text' => 'Your enthusiasm shone through in your playing, and I very much enjoyed seeing you perform.', 'who' => 'MTB examiner', 'what' => 'Grade 2 Piano · Merit'],
  ['text' => 'Your enthusiastic playing and a lovely crisp staccato touch reflected the bright and energetic mood of your pieces.', 'who' => 'MTB examiner', 'what' => 'Grade 2 Piano · Recital'],
  ['text' => 'You played your Scales and Arpeggios at a very impressive tempo; well done.', 'who' => 'MTB examiner', 'what' => 'Grade 2 Piano · Technical'],
];

$BMA_EXAM_BOARDS = [
  ['abbr' => 'ABRSM',   'name' => 'Associated Board of the Royal Schools of Music'],
  ['abbr' => 'Trinity', 'name' => 'Trinity College London'],
  ['abbr' => 'RSL',     'name' => 'Rockschool'],
  ['abbr' => 'LCM',     'name' => 'London College of Music'],
  ['abbr' => 'MTB',     'name' => "Music Teachers' Board"],
];

$BMA_FAQS = [
  ['q' => 'Is the trial lesson really free?', 'a' => 'Yes. Your first lesson is free with no obligation. It is a chance to meet the teacher, try the instrument and see if it feels right. No payment is taken upfront.'],
  ['q' => 'What age can my child start?', 'a' => 'Piano from age 4, violin from 5, guitar from around 6, and singing and theory from around 7. Adults are just as welcome, whether you are a complete beginner or returning after years away.'],
  ['q' => 'Do I need my own instrument?', 'a' => 'Not for the trial. For practice at home we will help you choose a good starter instrument for your budget. A simple keyboard is fine for a beginner pianist.'],
  ['q' => 'How much do lessons cost?', 'a' => 'Lessons are £' . BMA_PRICE_30 . ' for 30 minutes or £' . BMA_PRICE_60 . ' for an hour, the same for every instrument. There are no registration fees. Exam entry fees are paid separately to the exam board.'],
  ['q' => 'Do you prepare students for exams?', 'a' => 'Yes. We prepare students for ABRSM, Trinity, Rockschool (RSL), LCM and MTB graded exams, and our students regularly achieve Merits and Distinctions. Exams are always optional.'],
  ['q' => 'Do students get to perform?', 'a' => 'Yes. We hold student showcases where everyone can perform in front of family and friends. It is one of the best ways to build confidence.'],
];

function bma_course_url(string $slug): string { return SITE_URL . '/course.php?c=' . urlencode($slug); }
function bma_img(string $path): string { return SITE_URL . '/images/' . $path; }
function bma_video(string $id): string { return SITE_URL . '/media/videos/' . $id . '.mp4'; }
function bma_poster(string $id): string { return SITE_URL . '/images/posters/' . $id . '.webp'; }
function e($s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
