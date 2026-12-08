<?php

namespace App\Service;

use Dompdf\Dompdf;
use Dompdf\Options;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rend un gabarit HTML en fichier PDF téléchargeable.
 *
 * Le seul endroit du projet où Dompdf est instancié : les écrans lui donnent du
 * HTML et récupèrent une réponse. Un second appelant qui recopierait ces
 * réglages finirait par en oublier un — et l'oubli est muet, le PDF sort
 * simplement mal.
 *
 * Trois précautions, dans cet ordre d'importance :
 *
 * - **`DejaVu Sans` par défaut.** C'est la police embarquée par Dompdf qui porte
 *   les accents. Avec Helvetica, « Pâté » sort « P?t? » — sur un document qu'on
 *   envoie au cabinet ou qu'on classe, et sans le moindre avertissement.
 * - **Aucune ressource distante** (`isRemoteEnabled` laissé à faux). Un PDF doit
 *   sortir quand Internet est coupé, comme le reste de ce logiciel ; le logo
 *   voyage donc en `data:` URI, à la charge de l'appelant.
 * - **PHP désactivé dans le gabarit** : le HTML qu'on rend contient des libellés
 *   d'articles et des commentaires saisis à l'écran. Rien de ce qui vient de la
 *   base ne doit pouvoir s'exécuter.
 */
class GenerateurPdf
{
    /**
     * @param string $html        document complet (`<!DOCTYPE html>…`)
     * @param string $nomFichier  nom proposé au téléchargement, extension comprise
     * @param bool   $telecharger vrai pour forcer l'enregistrement, faux pour
     *                            afficher dans la visionneuse du navigateur
     */
    public function reponse(string $html, string $nomFichier, bool $telecharger = true): Response
    {
        $dompdf = $this->dompdf();
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->render();

        return $this->emballer((string) $dompdf->output(), $nomFichier, $telecharger);
    }

    /**
     * PDF au format du papier thermique : 58 mm de large, **hauteur ajustée au
     * contenu**. Une hauteur fixe laisserait une longue bande blanche sous un
     * rapport court — ou dérouler des mètres de papier si on l'imprime.
     *
     * Deux passes : la première rend le document sur une bande très haute et
     * relève où s'arrête le `<body>` ; la seconde le rend sur une page de cette
     * hauteur exacte. Le gabarit doit poser `@page { margin: 0 }`.
     */
    public function reponseTicket58(string $html, string $nomFichier, bool $telecharger = true): Response
    {
        $largeur = 58 / 25.4 * 72; // points PDF

        $mesure = $this->dompdf();
        $mesure->setPaper([0, 0, $largeur, self::HAUTEUR_MESURE]);
        $bas = 0.0;
        $mesure->setCallbacks([[
            'event' => 'end_frame',
            'f' => static function ($frame) use (&$bas): void {
                if ('body' === strtolower((string) $frame->get_node()->nodeName)) {
                    [, $y, , $h] = $frame->get_border_box();
                    $bas = max($bas, (float) $y + (float) $h);
                }
            },
        ]]);
        $mesure->loadHtml($html, 'UTF-8');
        $mesure->render();

        // Un millimètre de marge, pour qu'un arrondi ne pousse pas la dernière
        // ligne sur une seconde page.
        $hauteur = min(self::HAUTEUR_MESURE, ($bas > 0 ? $bas : self::HAUTEUR_MESURE) + 72 / 25.4);

        $dompdf = $this->dompdf();
        $dompdf->setPaper([0, 0, $largeur, $hauteur]);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->render();

        return $this->emballer((string) $dompdf->output(), $nomFichier, $telecharger);
    }

    /** Bande de mesure : environ 3,5 m, bien au-delà de tout rapport de caisse. */
    private const HAUTEUR_MESURE = 10000.0;

    private function dompdf(): Dompdf
    {
        $options = new Options();
        $options->setDefaultFont('DejaVu Sans');
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setDefaultPaperSize('A4');

        return new Dompdf($options);
    }

    private function emballer(string $contenu, string $nomFichier, bool $telecharger): Response
    {
        $reponse = new Response($contenu);
        $reponse->headers->set('Content-Type', 'application/pdf');
        $reponse->headers->set('Content-Disposition', $reponse->headers->makeDisposition(
            $telecharger ? 'attachment' : 'inline',
            $nomFichier,
            // Repli ASCII : un nom accentué est illisible pour les navigateurs
            // qui ne lisent pas `filename*`, et le téléchargement échoue.
            $this->translitterer($nomFichier),
        ));

        return $reponse;
    }

    /**
     * Nom de fichier de secours, sans accent ni caractère qui demanderait à être
     * échappé dans un en-tête HTTP.
     */
    private function translitterer(string $nom): string
    {
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT', $nom);

        return preg_replace('/[^A-Za-z0-9._-]+/', '-', false !== $ascii ? $ascii : $nom) ?? 'document.pdf';
    }
}
