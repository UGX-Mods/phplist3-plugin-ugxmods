<?php
/**
 * Plugin for UGX-Mods.com
 */
class ugxmods extends phplistPlugin
{
    public $name = 'UGX-Mods';
    public $authors = 'a.diller@dolphbit.de';
    public $description = 'Plugin for UGX-Mods to add features, improvements, fixes and handle various limitations of phplist3.';
    public $version = '1.0.0';
    public $documentationUrl = 'https://ugxmods.atlassian.net/wiki/spaces/UGXLDEV/pages/5406814/Newsletter+System';


    public function __construct()
    {
        $this->coderoot = dirname(__FILE__) . '/' . __CLASS__ . '/';
        parent::__construct();
    }

    /** sendMessageTabSave
     * called before a campaign is being saved. All data will be saved by phpList,
     * but you can capture it here and save it elsewhere if you need to.
     *
     * @param int $messageid: id of the campaign
     * @param array $data: associative array with all data
     */
    public function sendMessageTabSave($messageid = 0, $data = array())
    {
        $key = 'ugx_campaign_subtitle';
        if (!empty($data[$key])) {
            // couldn't find a better way for validation
            $validated = $data[$key];
            $data[$key] = !is_string($data[$key]) ? '' : substr($data[$key], 0, 128);
            if ($validated !== $data[$key]) {
                setMessageData($messageid, $key, $validated);
                $data[$key] = $validated;
            }
        }
        return '';
    }

    public function parseOutgoingTextMessage($messageid, $content, $destination, $userdata = null)
    {
        return $this->replacePlaceholders($messageid, $content, $destination, false);
    }

    public function parseOutgoingHTMLMessage($messageid, $content, $destination, $userdata = null)
    {
        return $this->replacePlaceholders($messageid, $content, $destination, true);
    }

    public function parseOutgoingSystemTextMessage($content, $destination, $subject)
    {
        return $this->replacePlaceholders(null, $content, $destination, false);
    }

    public function parseOutgoingSystemHTMLMessage($content, $destination, $subject)
    {
        // remove empty 
        $content = $this->removeEmptyOrReplaceConfirmationInfo($content);

        // convert text list into ul/li (nicer list)
        $content = $this->convertTextListIntoHtmlList($content);

        return $this->replacePlaceholders(null, $content, $destination, true);
    }

    public function processHtml2Text($step, &$text)
    {
        if ($step === 'post') {
            $text = trim($text);
            return;
        }

        // this will ensure the follow social links are correct, they have no title attribute (MJML :c) and only contain an image
        // this will break social links, so we get the alt/title from the img
        $text = preg_replace_callback('/<a\b([^>]*)>\s*<img\b([^>]+)>\s*<\/a>/i', function ($match) {
            // Extract a's attributes
            [$full, $a_attrs, $img_attrs] = $match;
            // Check if <a> already has a title
            if (preg_match('/\btitle=["\'][^"\']*["\']/i', $a_attrs)) {
                return $full; // has a tilt,e ignore this
            }

            // Get alt/title from img
            preg_match('/\balt=["\']([^"\']*)["\']/i', $img_attrs, $alt_match);
            preg_match('/\btitle=["\']([^"\']*)["\']/i', $img_attrs, $title_match);
            $img_text = $alt_match[1] ?? $title_match[1] ?? '';

            // Reconstruct <a> tag with textual alt/title in place of <img>
            return "<a{$a_attrs}>{$img_text}</a>";
        }, $text);

        // during testing I noticed that links text are sometimes in multiple lines, might be due to formatter and debugging
        // nevertheless, simply remove all new lines in it, we don't do this
        $text = preg_replace_callback('/(<a\b[^>]*>)(.*?)(<\/a>)/is', function ($matches) {
            $startTag = $matches[1];
            $content = $matches[2];
            $endTag = $matches[3];
            return $startTag . trim(preg_replace('/[\r\n]+/u', ' ', $content)) . $endTag;
        }, $text);

        // remove the title tag
        $text = preg_replace('/<title\b[^>]*>.*?<\/title>/si', '', $text, 1);

        // Remove the preheader for the plaintext version
        // (preview text is used for HTML emails, so that they show the correct preview message and not some weird header html markup) 
        $text = preg_replace('/<div\b[^>]*>\s*<span[^>]*class="preheader"[^>]*>.*?<\/span>\s*<\/div>/si', '', $text, 1);

        // Remove the header for the plaintext version
        $text = preg_replace_callback(
            '/(<table\b[^>]*class="[^"]*\bsection-header\b[^"]*"[^>]*>.*?<\/table>)/si',
            function ($matches) {
                if (preg_match('/<td\s+[^>]*class="[^"]*\bsubtitle\b[^"]*"[^>]*>(.*?)<\/td>/is', $matches[1], $m)) {
                    return "\n> {$m[1]}\n\n";
                }
                return '';
            },
            $text,
            1
        );

        // replace html lists (ul will be automatically cleaned up)
        $text = preg_replace('/<li>(.+?)<\/li>/is', '* ${1}<br/>', $text);
    }

    /**
     * Convert the text list into html list, by finding and the `block-lists` and `block-userdata` class
     * 
     * * entry1
     * * entry2
     * 
     * <ul>
     *  <li>entry1</li>
     *  <li>entry2</li>
     * </ul>
     * 
     * @param mixed $html
     * @return array|string|null
     */
    private function convertTextListIntoHtmlList($html)
    {
        // Find the [LISTS] td, identified by `block-lists` class
        $pattern = '/(<td[^>]*class="[^"]*block-(?:lists|userdata)[^"]*"[^>]*>\s*<div[^>]*>)(.*?)(<\/div>\s*<\/td>)/is';
        return preg_replace_callback($pattern, function ($matches) {
            $lines = preg_split('/\r\n|\r|\n/', trim($matches[2]));

            $listItems = [];
            foreach ($lines as $line) {
                $line = preg_replace('/^[\s\*]+/', '', trim($line));
                if (empty($line)) {
                    continue;
                }
                $listItems[] = '<li>' . htmlspecialchars($line) . '</li>';
            }

            $htmlList = '<ul>' . implode('', $listItems) . '</ul>';
            return "{$matches[1]}$htmlList{$matches[3]}";
        }, $html);
    }

    /**
     * This will remove the surrounding html block wrapped within [CONFIRMATIONINFO]
     * It either replaces it with the content or if empty removes it completely
     * 
     * @param string $html
     * @return string
     */
    private function removeEmptyOrReplaceConfirmationInfo(string $html)
    {
        $pattern = '/(<tr[^>]*>\s*<td[^>]*class="[^"]*block-confirmation-info[^"]*"[^>]*>\s*<div[^>]*>)(.*?)(<\/div>\s*<\/td>\s*<\/tr>)/is';
        return preg_replace_callback($pattern, fn($matches) => empty(trim($matches[2])) ? '' : $matches[2], $html);
    }

    private function replacePlaceholders(mixed $messageid, string $content, string $destination, bool $isHtml)
    {
        global $cached;

        if (empty($content)) {
            return $content;
        }

        $placeholders = [
            '[FROMEMAIL]' => !empty($messageid) && !empty($cached[$messageid]['fromemail']) ? $cached[$messageid]["fromemail"] : getConfig('message_from_address'),
            '[VCARDURL]' => htmlentities(getConfig('vcardurl')),
            '[DATE_YEAR]' => date('Y'),
            '[EMAIL]' => $destination // forwarded emails don't replace this placeholder by default!
        ];

        if (!empty($messageid)) {
            $data = loadMessageData($messageid);
            $placeholders['[SUBTITLE]'] = (empty($data) || empty($data['ugx_campaign_subtitle'])) ? '' : $data['ugx_campaign_subtitle'];
        }

        // use escaped key versions as well (probably not needed in this case, but core does this as well)
        foreach ($placeholders as $key => $val) {
            $placeholders[htmlentities($key, ENT_QUOTES, 'UTF-8')] = $val;
            $placeholders[str_ireplace(' ', '&nbsp;', $key)] = $val;
        }

        return str_ireplace(array_keys($placeholders), array_values($placeholders), $content);
    }
}
