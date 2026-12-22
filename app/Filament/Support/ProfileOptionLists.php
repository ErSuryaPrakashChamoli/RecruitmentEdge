<?php

namespace App\Filament\Support;

use App\Services\ClientRegion;

/**
 * The values offered by the Qualification, City, State and Country dropdowns (ProfileOptionSelect) and by the city
 * suggestions on the careers site and the candidate portal. Picking from one list keeps the data comparable: "B.A.", never "Ba", "BA" and
 * "Bachelor of Arts" side by side. The text is what is stored, so renaming an entry here does not rename it on existing
 * records.
 */
class ProfileOptionLists
{
    /**
     * @var array<string, list<string>>
     */
    public const array QUALIFICATIONS = [
        'General' => [
            'Any Graduate', 'Any Post Graduate', "Bachelor's Degree", "Master's Degree", '10th Pass', '12th Pass', 'Below 10th', 'ITI', 'Diploma', 'Polytechnic Diploma',
        ],
        'Engineering & Technology' => [
            'B.Tech', 'B.E.', 'M.Tech', 'M.E.', 'BCA', 'MCA', 'B.Sc (IT / Computer Science)', 'M.Sc (IT / Computer Science)', 'Diploma in Engineering', 'PG Diploma (IT)',
        ],
        'Commerce & Management' => [
            'B.Com', 'M.Com', 'BBA', 'BBM', 'BMS', 'MBA', 'PGDM', 'Executive MBA', 'CA', 'CA (Inter)', 'CMA', 'CS', 'CFA', 'PG Diploma (HR)', 'PG Diploma (Finance)', 'PG Diploma (Marketing)',
        ],
        'Arts, Science & Education' => [
            'B.A.', 'M.A.', 'B.Sc', 'M.Sc', 'B.Ed', 'M.Ed', 'MSW', 'BSW', 'M.Phil', 'Ph.D',
        ],
        'Law, Design & Media' => [
            'LLB', 'LLM', 'BA LLB', 'BFA', 'MFA', 'B.Des', 'M.Des', 'B.Arch', 'M.Arch', 'BJMC', 'MJMC',
        ],
        'Medical & Pharmacy' => [
            'MBBS', 'MD', 'MS', 'BDS', 'MDS', 'BAMS', 'BHMS', 'B.Pharm', 'M.Pharm', 'D.Pharm', 'B.Sc Nursing', 'GNM', 'ANM', 'BPT', 'MPT', 'DMLT',
        ],
        'Hospitality & Travel' => [
            'BHM', 'MHM', 'Diploma in Hotel Management', 'Diploma in Travel & Tourism', 'Diploma in Aviation',
        ],
    ];

    private const string ABROAD = 'Outside India';

    /**
     * @var array<string, list<string>>
     */
    public const array CITIES = [
        'Delhi NCR' => ['New Delhi', 'Gurugram', 'Noida', 'Greater Noida', 'Ghaziabad', 'Faridabad'],
        'Metro cities' => ['Mumbai', 'Bengaluru', 'Hyderabad', 'Chennai', 'Kolkata', 'Pune', 'Ahmedabad'],
        'Andhra Pradesh' => ['Visakhapatnam', 'Vijayawada', 'Guntur', 'Nellore', 'Tirupati', 'Kurnool', 'Rajahmundry', 'Kakinada', 'Anantapur'],
        'Assam & North East' => ['Guwahati', 'Dibrugarh', 'Silchar', 'Jorhat', 'Shillong', 'Agartala', 'Imphal', 'Aizawl', 'Kohima', 'Dimapur', 'Itanagar', 'Gangtok'],
        'Bihar' => ['Patna', 'Gaya', 'Bhagalpur', 'Muzaffarpur', 'Darbhanga', 'Purnia'],
        'Chandigarh & Punjab' => ['Chandigarh', 'Mohali', 'Ludhiana', 'Amritsar', 'Jalandhar', 'Patiala', 'Bathinda', 'Zirakpur'],
        'Chhattisgarh' => ['Raipur', 'Bhilai', 'Bilaspur', 'Durg', 'Korba'],
        'Goa' => ['Panaji', 'Margao', 'Vasco da Gama'],
        'Gujarat' => ['Surat', 'Vadodara', 'Rajkot', 'Gandhinagar', 'Bhavnagar', 'Jamnagar', 'Junagadh', 'Anand', 'Vapi', 'Bharuch', 'Ankleshwar', 'Morbi', 'Mehsana', 'Gandhidham'],
        'Haryana' => ['Panipat', 'Sonipat', 'Ambala', 'Karnal', 'Rohtak', 'Hisar', 'Panchkula', 'Yamunanagar', 'Manesar', 'Rewari', 'Bahadurgarh', 'Kurukshetra', 'Palwal'],
        'Himachal Pradesh' => ['Shimla', 'Baddi', 'Solan', 'Dharamshala', 'Mandi', 'Una'],
        'Jammu & Kashmir' => ['Srinagar', 'Jammu', 'Leh'],
        'Jharkhand' => ['Ranchi', 'Jamshedpur', 'Dhanbad', 'Bokaro', 'Deoghar', 'Hazaribagh'],
        'Karnataka' => ['Mysuru', 'Mangaluru', 'Hubballi', 'Dharwad', 'Belagavi', 'Davanagere', 'Ballari', 'Tumakuru', 'Shivamogga', 'Udupi', 'Kalaburagi', 'Hosapete'],
        'Kerala' => ['Kochi', 'Thiruvananthapuram', 'Kozhikode', 'Thrissur', 'Kollam', 'Kannur', 'Palakkad', 'Kottayam', 'Alappuzha', 'Malappuram'],
        'Madhya Pradesh' => ['Indore', 'Bhopal', 'Jabalpur', 'Gwalior', 'Ujjain', 'Sagar', 'Ratlam', 'Satna', 'Rewa', 'Dewas'],
        'Maharashtra' => ['Navi Mumbai', 'Thane', 'Nagpur', 'Nashik', 'Chhatrapati Sambhajinagar', 'Solapur', 'Kolhapur', 'Kalyan', 'Vasai-Virar', 'Pimpri-Chinchwad', 'Amravati', 'Sangli', 'Satara', 'Jalgaon', 'Nanded', 'Akola', 'Latur', 'Ahilyanagar', 'Panvel'],
        'Odisha' => ['Bhubaneswar', 'Cuttack', 'Rourkela', 'Sambalpur', 'Berhampur', 'Puri', 'Balasore'],
        'Puducherry' => ['Puducherry'],
        'Rajasthan' => ['Jaipur', 'Jodhpur', 'Udaipur', 'Kota', 'Ajmer', 'Bikaner', 'Alwar', 'Bhilwara', 'Sikar', 'Bhiwadi', 'Neemrana', 'Sri Ganganagar'],
        'Tamil Nadu' => ['Coimbatore', 'Madurai', 'Tiruchirappalli', 'Salem', 'Tiruppur', 'Erode', 'Vellore', 'Tirunelveli', 'Hosur', 'Thoothukudi', 'Thanjavur', 'Dindigul', 'Kanchipuram', 'Nagercoil'],
        'Telangana' => ['Warangal', 'Karimnagar', 'Nizamabad', 'Khammam', 'Secunderabad', 'Mahabubnagar'],
        'Uttar Pradesh' => ['Lucknow', 'Kanpur', 'Agra', 'Varanasi', 'Meerut', 'Prayagraj', 'Bareilly', 'Aligarh', 'Moradabad', 'Gorakhpur', 'Saharanpur', 'Jhansi', 'Mathura', 'Muzaffarnagar', 'Ayodhya', 'Hapur', 'Bulandshahr', 'Firozabad', 'Shahjahanpur'],
        'Uttarakhand' => ['Dehradun', 'Haridwar', 'Rishikesh', 'Haldwani', 'Roorkee', 'Rudrapur', 'Kashipur', 'Nainital'],
        'West Bengal' => ['Howrah', 'Siliguri', 'Durgapur', 'Asansol', 'Kharagpur', 'Haldia', 'Bardhaman', 'Malda'],
        self::ABROAD => ['Dubai', 'Abu Dhabi', 'Sharjah', 'Doha', 'Riyadh', 'Kuwait City', 'Muscat', 'Manama', 'Singapore', 'London', 'Kathmandu', 'Dhaka', 'Colombo'],
    ];

    /**
     * Other names people type => the listed city.
     *
     * @var array<string, string>
     */
    public const array CITY_ALIASES = [
        'Delhi' => 'New Delhi', 'Gurgaon' => 'Gurugram', 'Bombay' => 'Mumbai', 'Bangalore' => 'Bengaluru', 'Madras' => 'Chennai', 'Calcutta' => 'Kolkata', 'Poona' => 'Pune',
        'Baroda' => 'Vadodara', 'Vizag' => 'Visakhapatnam', 'Mysore' => 'Mysuru', 'Mangalore' => 'Mangaluru', 'Hubli' => 'Hubballi', 'Belgaum' => 'Belagavi', 'Bellary' => 'Ballari',
        'Tumkur' => 'Tumakuru', 'Shimoga' => 'Shivamogga', 'Gulbarga' => 'Kalaburagi', 'Hospet' => 'Hosapete', 'Cochin' => 'Kochi', 'Ernakulam' => 'Kochi', 'Trivandrum' => 'Thiruvananthapuram',
        'Calicut' => 'Kozhikode', 'Trichur' => 'Thrissur', 'Alleppey' => 'Alappuzha', 'Trichy' => 'Tiruchirappalli', 'Tuticorin' => 'Thoothukudi', 'Tanjore' => 'Thanjavur',
        'Aurangabad' => 'Chhatrapati Sambhajinagar', 'Ahmednagar' => 'Ahilyanagar', 'Allahabad' => 'Prayagraj', 'Banaras' => 'Varanasi', 'Faizabad' => 'Ayodhya', 'Simla' => 'Shimla',
        'Pondicherry' => 'Puducherry', 'Burdwan' => 'Bardhaman', 'Greater Faridabad' => 'Faridabad', 'Sonepat' => 'Sonipat',
    ];

    /**
     * Cities listed under a heading that is not their state ("Delhi NCR", "Metro cities", "Outside India" …) => their
     * state. Every other listed city is in the state its heading names.
     *
     * @var array<string, string>
     */
    public const array CITY_STATES = [
        'New Delhi' => 'Delhi', 'Gurugram' => 'Haryana', 'Faridabad' => 'Haryana', 'Noida' => 'Uttar Pradesh', 'Greater Noida' => 'Uttar Pradesh', 'Ghaziabad' => 'Uttar Pradesh',
        'Mumbai' => 'Maharashtra', 'Pune' => 'Maharashtra', 'Bengaluru' => 'Karnataka', 'Hyderabad' => 'Telangana', 'Chennai' => 'Tamil Nadu', 'Kolkata' => 'West Bengal', 'Ahmedabad' => 'Gujarat',
        'Guwahati' => 'Assam', 'Dibrugarh' => 'Assam', 'Silchar' => 'Assam', 'Jorhat' => 'Assam', 'Shillong' => 'Meghalaya', 'Agartala' => 'Tripura', 'Imphal' => 'Manipur', 'Aizawl' => 'Mizoram',
        'Kohima' => 'Nagaland', 'Dimapur' => 'Nagaland', 'Itanagar' => 'Arunachal Pradesh', 'Gangtok' => 'Sikkim',
        'Chandigarh' => 'Chandigarh', 'Mohali' => 'Punjab', 'Ludhiana' => 'Punjab', 'Amritsar' => 'Punjab', 'Jalandhar' => 'Punjab', 'Patiala' => 'Punjab', 'Bathinda' => 'Punjab', 'Zirakpur' => 'Punjab',
        'Leh' => 'Ladakh',
        'Dubai' => 'Dubai', 'Abu Dhabi' => 'Abu Dhabi', 'Sharjah' => 'Sharjah',
    ];

    /**
     * Listed cities that share their name with a town in another state (Bilaspur in Himachal Pradesh, Srinagar in
     * Uttarakhand), so the name alone does not say the state.
     *
     * @var list<string>
     */
    private const array SHARED_NAMES = ['Berhampur', 'Bilaspur', 'Chhatrapati Sambhajinagar', 'Kota', 'Raipur', 'Rudrapur', 'Sagar', 'Shahjahanpur', 'Srinagar', 'Udaipur', 'Una'];

    /**
     * Listed cities outside India => their country.
     *
     * @var array<string, string>
     */
    public const array CITY_COUNTRIES = [
        'Dubai' => 'United Arab Emirates', 'Abu Dhabi' => 'United Arab Emirates', 'Sharjah' => 'United Arab Emirates', 'Doha' => 'Qatar', 'Riyadh' => 'Saudi Arabia', 'Kuwait City' => 'Kuwait',
        'Muscat' => 'Oman', 'Manama' => 'Bahrain', 'Singapore' => 'Singapore', 'London' => 'United Kingdom', 'Kathmandu' => 'Nepal', 'Dhaka' => 'Bangladesh', 'Colombo' => 'Sri Lanka',
    ];

    /** The country most of the lists are about. */
    public const string HOME_COUNTRY = 'India';

    /**
     * Countries whose entry here is not how ClientRegion::countryName() writes them.
     *
     * @var array<string, string>
     */
    private const array COUNTRY_NAMES = [
        'AG' => 'Antigua and Barbuda', 'BA' => 'Bosnia and Herzegovina', 'CD' => 'Democratic Republic of the Congo', 'CG' => 'Congo', 'CI' => "Côte d'Ivoire", 'CV' => 'Cabo Verde',
        'HK' => 'Hong Kong', 'KN' => 'Saint Kitts and Nevis', 'LC' => 'Saint Lucia', 'MM' => 'Myanmar', 'MO' => 'Macao', 'PS' => 'Palestine', 'ST' => 'Sao Tome and Principe',
        'TT' => 'Trinidad and Tobago', 'VC' => 'Saint Vincent and the Grenadines',
    ];

    /**
     * The states of the countries that have a list; for any other country the state is typed.
     *
     * @var array<string, array<string, list<string>>>
     */
    public const array STATES = [
        'India' => [
            'States' => [
                'Andhra Pradesh', 'Arunachal Pradesh', 'Assam', 'Bihar', 'Chhattisgarh', 'Goa', 'Gujarat', 'Haryana', 'Himachal Pradesh', 'Jharkhand', 'Karnataka', 'Kerala', 'Madhya Pradesh',
                'Maharashtra', 'Manipur', 'Meghalaya', 'Mizoram', 'Nagaland', 'Odisha', 'Punjab', 'Rajasthan', 'Sikkim', 'Tamil Nadu', 'Telangana', 'Tripura', 'Uttar Pradesh', 'Uttarakhand', 'West Bengal',
            ],
            'Union territories' => [
                'Andaman & Nicobar Islands', 'Chandigarh', 'Dadra & Nagar Haveli and Daman & Diu', 'Delhi', 'Jammu & Kashmir', 'Ladakh', 'Lakshadweep', 'Puducherry',
            ],
        ],
        'United Arab Emirates' => [
            'Emirates' => ['Abu Dhabi', 'Ajman', 'Dubai', 'Fujairah', 'Ras Al Khaimah', 'Sharjah', 'Umm Al Quwain'],
        ],
    ];

    /**
     * Other names people type => the listed state.
     *
     * @var array<string, string>
     */
    public const array STATE_ALIASES = [
        'Orissa' => 'Odisha', 'Pondicherry' => 'Puducherry', 'Uttaranchal' => 'Uttarakhand', 'New Delhi' => 'Delhi', 'NCT of Delhi' => 'Delhi', 'J&K' => 'Jammu & Kashmir', 'UP' => 'Uttar Pradesh',
        'MP' => 'Madhya Pradesh', 'Daman & Diu' => 'Dadra & Nagar Haveli and Daman & Diu',
    ];

    /**
     * @var array<string, list<string>>
     */
    public const array COUNTRIES = [
        'Common' => [
            'India', 'United Arab Emirates', 'Saudi Arabia', 'Qatar', 'Oman', 'Kuwait', 'Bahrain', 'Singapore', 'United Kingdom', 'United States', 'Canada', 'Australia', 'Nepal', 'Bangladesh', 'Sri Lanka',
        ],
        'All other countries' => [
            'Afghanistan', 'Albania', 'Algeria', 'Andorra', 'Angola', 'Antigua and Barbuda', 'Argentina', 'Armenia', 'Austria', 'Azerbaijan', 'Bahamas', 'Barbados', 'Belarus', 'Belgium', 'Belize',
            'Benin', 'Bhutan', 'Bolivia', 'Bosnia and Herzegovina', 'Botswana', 'Brazil', 'Brunei', 'Bulgaria', 'Burkina Faso', 'Burundi', 'Cabo Verde', 'Cambodia', 'Cameroon',
            'Central African Republic', 'Chad', 'Chile', 'China', 'Colombia', 'Comoros', 'Congo', 'Costa Rica', "Côte d'Ivoire", 'Croatia', 'Cuba', 'Cyprus', 'Czechia',
            'Democratic Republic of the Congo', 'Denmark', 'Djibouti', 'Dominica', 'Dominican Republic', 'Ecuador', 'Egypt', 'El Salvador', 'Equatorial Guinea', 'Eritrea', 'Estonia', 'Eswatini',
            'Ethiopia', 'Fiji', 'Finland', 'France', 'Gabon', 'Gambia', 'Georgia', 'Germany', 'Ghana', 'Greece', 'Grenada', 'Guatemala', 'Guinea', 'Guinea-Bissau', 'Guyana', 'Haiti', 'Honduras',
            'Hong Kong', 'Hungary', 'Iceland', 'Indonesia', 'Iran', 'Iraq', 'Ireland', 'Israel', 'Italy', 'Jamaica', 'Japan', 'Jordan', 'Kazakhstan', 'Kenya', 'Kiribati', 'Kosovo', 'Kyrgyzstan', 'Laos',
            'Latvia', 'Lebanon', 'Lesotho', 'Liberia', 'Libya', 'Liechtenstein', 'Lithuania', 'Luxembourg', 'Macao', 'Madagascar', 'Malawi', 'Malaysia', 'Maldives', 'Mali', 'Malta', 'Marshall Islands',
            'Mauritania', 'Mauritius', 'Mexico', 'Micronesia', 'Moldova', 'Monaco', 'Mongolia', 'Montenegro', 'Morocco', 'Mozambique', 'Myanmar', 'Namibia', 'Nauru', 'Netherlands', 'New Zealand',
            'Nicaragua', 'Niger', 'Nigeria', 'North Korea', 'North Macedonia', 'Norway', 'Pakistan', 'Palau', 'Palestine', 'Panama', 'Papua New Guinea', 'Paraguay', 'Peru', 'Philippines', 'Poland',
            'Portugal', 'Romania', 'Russia', 'Rwanda', 'Saint Kitts and Nevis', 'Saint Lucia', 'Saint Vincent and the Grenadines', 'Samoa', 'San Marino', 'Sao Tome and Principe', 'Senegal', 'Serbia',
            'Seychelles', 'Sierra Leone', 'Slovakia', 'Slovenia', 'Solomon Islands', 'Somalia', 'South Africa', 'South Korea', 'South Sudan', 'Spain', 'Sudan', 'Suriname', 'Sweden', 'Switzerland',
            'Syria', 'Taiwan', 'Tajikistan', 'Tanzania', 'Thailand', 'Timor-Leste', 'Togo', 'Tonga', 'Trinidad and Tobago', 'Tunisia', 'Türkiye', 'Turkmenistan', 'Tuvalu', 'Uganda', 'Ukraine',
            'Uruguay', 'Uzbekistan', 'Vanuatu', 'Vatican City', 'Venezuela', 'Vietnam', 'Yemen', 'Zambia', 'Zimbabwe',
        ],
    ];

    /**
     * Other names people type => the listed country.
     *
     * @var array<string, string>
     */
    public const array COUNTRY_ALIASES = [
        'UAE' => 'United Arab Emirates', 'UK' => 'United Kingdom', 'England' => 'United Kingdom', 'Great Britain' => 'United Kingdom', 'USA' => 'United States', 'America' => 'United States',
        'KSA' => 'Saudi Arabia', 'Bharat' => 'India', 'Holland' => 'Netherlands', 'Turkey' => 'Türkiye', 'Burma' => 'Myanmar', 'Ivory Coast' => "Côte d'Ivoire", 'Swaziland' => 'Eswatini',
    ];

    /**
     * A country as COUNTRIES lists it; the client's own unless $code says another.
     */
    public static function homeCountry(?string $code = null): string
    {
        $code ??= ClientRegion::country();

        return self::COUNTRY_NAMES[$code] ?? ClientRegion::countryName($code);
    }

    /**
     * The code (ISO 3166) of a listed country; null for one that is not listed.
     */
    public static function countryCode(?string $country): ?string
    {
        return blank($country) ? null : array_find_key(ClientRegion::countries(), fn (string $name, string $code): bool => self::homeCountry($code) === $country);
    }

    /**
     * The cities to choose from: for a client outside India its own country's and then the others abroad come first.
     *
     * @return array<string, list<string>>
     */
    public static function cities(): array
    {
        if (ClientRegion::isIndia()) {
            return self::CITIES;
        }

        $home = self::homeCountry();
        $abroad = self::CITIES[self::ABROAD];
        $own = array_values(array_filter($abroad, fn (string $city): bool => self::CITY_COUNTRIES[$city] === $home));

        return array_filter([$home => $own, 'Other countries' => array_values(array_diff($abroad, $own)), ...array_diff_key(self::CITIES, [self::ABROAD => true])]);
    }

    /**
     * The countries to choose from, the client's own first.
     *
     * @return array<string, list<string>>
     */
    public static function countries(): array
    {
        $home = self::homeCountry();
        $groups = array_map(fn (array $countries): array => array_values(array_diff($countries, [$home])), self::COUNTRIES);

        return [...$groups, 'Common' => [$home, ...$groups['Common']]];
    }

    /**
     * The state a listed city is in; null for a city that is not listed, or whose country has no state here.
     */
    public static function stateOf(?string $city): ?string
    {
        if (isset(self::CITY_STATES[$city])) {
            return self::CITY_STATES[$city];
        }

        $heading = self::headingOf($city);

        return in_array($heading, self::statesIn(self::HOME_COUNTRY), true) ? $heading : null;
    }

    /**
     * The listed city somebody means, however they write it: "NOIDA", "Gurgaon", "Noida Sector 62", "Pune branch office".
     */
    public static function cityMeant(?string $written): ?string
    {
        $plain = fn (string $name): string => (string) preg_replace('/[^a-z]/', '', mb_strtolower($name));
        $meant = $plain((string) preg_replace('/\b(head|corporate|registered|regional|branch|office|ho|hq|unit|plant|campus|sector|phase|block)\b/i', '', (string) $written));

        if ($meant === '') {
            return null;
        }

        return array_find(array_merge(...array_values(self::CITIES)), fn (string $city): bool => $plain($city) === $meant)
            ?? array_find(self::CITY_ALIASES, fn (string $city, string $alias): bool => $plain($alias) === $meant);
    }

    /**
     * The state a city is in beyond doubt, however it is written; null for one that is not listed or shares its name with
     * a town in another state.
     */
    public static function onlyStateOf(?string $city): ?string
    {
        $meant = self::cityMeant($city);

        return in_array($meant, self::SHARED_NAMES, true) ? null : self::stateOf($meant);
    }

    /**
     * The country a listed city is in; null for a city that is not listed.
     */
    public static function countryOf(?string $city): ?string
    {
        return self::CITY_COUNTRIES[$city] ?? (self::headingOf($city) !== null ? self::HOME_COUNTRY : null);
    }

    /**
     * @return list<string>
     */
    public static function statesIn(?string $country): array
    {
        return array_merge(...array_values(self::STATES[$country] ?? []));
    }

    private static function headingOf(?string $city): ?string
    {
        foreach (self::CITIES as $heading => $cities) {
            if (in_array($city, $cities, true)) {
                return $heading;
            }
        }

        return null;
    }
}
