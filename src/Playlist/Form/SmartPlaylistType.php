<?php

namespace App\Playlist\Form;

use App\Library\Entity\Genre;
use App\Playlist\Entity\SmartPlaylist;
use App\Playlist\Smart\AddedPeriod;
use App\Playlist\Smart\Dial;
use App\Playlist\Smart\SmartSort;
use App\Playlist\Smart\TrackLength;
use Doctrine\ORM\EntityRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

class SmartPlaylistType extends AbstractType
{
    private const ANY = 'Peu importe';

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $label = fn (AddedPeriod|TrackLength|SmartSort $choice) => mb_ucfirst($choice->label());

        // Drawn as sliders by the page.
        foreach (Dial::cases() as $dial) {
            $builder->add($dial->value, IntegerType::class, ['label' => $dial->label(), 'required' => false]);
        }

        $builder
            ->add('name', TextType::class, [
                'label' => 'Nom',
                'constraints' => [
                    new Assert\NotBlank(message: 'Donne-lui un nom.'),
                    new Assert\Length(max: 50, maxMessage: 'Pas plus de {{ limit }} caractères.'),
                ],
            ])
            ->add('favorite', ChoiceType::class, [
                'label' => 'Favoris',
                'required' => false,
                'placeholder' => self::ANY,
                'choices' => ['Seulement mes favoris' => true, 'Sans mes favoris' => false],
            ])
            ->add('added', EnumType::class, [
                'label' => 'Ajoutés à la bibliothèque',
                'class' => AddedPeriod::class,
                'required' => false,
                'placeholder' => self::ANY,
                'choice_label' => $label,
            ])
            ->add('minListens', ChoiceType::class, [
                'label' => 'Mes écoutes',
                'required' => false,
                'placeholder' => self::ANY,
                'choices' => SmartPlaylist::LISTENS,
                'choice_label' => fn (int $listens) => mb_ucfirst(SmartPlaylist::listensLabel($listens)),
            ])
            ->add('unheardDays', ChoiceType::class, [
                'label' => 'Pas écoutés',
                'required' => false,
                'placeholder' => self::ANY,
                'choices' => SmartPlaylist::UNHEARD_DAYS,
                'choice_label' => fn (int $days) => mb_ucfirst(SmartPlaylist::unheardLabel($days)),
            ])
            ->add('length', EnumType::class, [
                'label' => 'Durée d\'un titre',
                'class' => TrackLength::class,
                'required' => false,
                'placeholder' => self::ANY,
                'choice_label' => $label,
            ])
            ->add('genres', EntityType::class, [
                'label' => 'Genres',
                'class' => Genre::class,
                'query_builder' => fn (EntityRepository $genres) => $genres->createQueryBuilder('g')->orderBy('SIZE(g.tracks)', 'DESC')->addOrderBy('g.name'),
                'choice_label' => 'name',
                'multiple' => true,
                'expanded' => true,
                'by_reference' => false,
                'required' => false,
            ])
            ->add('sort', EnumType::class, [
                'label' => 'Ordre',
                'class' => SmartSort::class,
                'choice_label' => $label,
            ])
            ->add('size', ChoiceType::class, [
                'label' => 'Taille',
                'choices' => SmartPlaylist::SIZES,
                'choice_label' => fn (int $size) => "$size titres au plus",
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => SmartPlaylist::class]);
    }
}
